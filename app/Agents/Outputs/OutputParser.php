<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use App\Agents\PlanItem;
use App\Agents\Role;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Single source of truth for converting an LLM's raw text output into
 * a typed AgentOutput subclass. Tolerant of:
 *  - leading/trailing whitespace
 *  - ```json fenced blocks
 *  - prose preceding/following the JSON object
 * Anything else (missing keys, wrong types, unknown action) is a hard
 * error — we'd rather surface the prompt-following bug than silently
 * persist garbage.
 */
final class OutputParser
{
    public function parse(Role $role, string $raw): AgentOutput
    {
        $decoded = $this->decode($raw);

        $action = $this->requireString($decoded, 'action');

        if ($action === 'needs_clarification') {
            $question = $this->requireString($decoded, 'question');
            return $this->emptyForRole($role, needsClarification: true, question: $question);
        }

        if ($action === 'needs_delegation') {
            $targetValue = $this->requireString($decoded, 'target_role');
            $target = Role::tryFrom($targetValue);
            if ($target === null || ! in_array($target, Role::plannableRoles(), true)) {
                throw new InvalidArgumentException(
                    "needs_delegation.target_role must be one of " . implode(', ', Role::plannableValues()) . "; got '{$targetValue}'."
                );
            }
            if ($target === $role) {
                throw new InvalidArgumentException("Agent cannot delegate to itself ('{$role->value}').");
            }
            $question = $this->requireString($decoded, 'question');
            return $this->emptyForRole(
                $role,
                needsClarification: false,
                question: $question,
                needsDelegation: true,
                delegationTarget: $target,
            );
        }

        if ($action === 'needs_wait') {
            $waitOn  = $this->requireString($decoded, 'wait_on_task_id');
            $reason  = $this->requireString($decoded, 'reason');
            return $this->emptyForRole(
                $role,
                needsClarification: false,
                question: $reason,
                needsWait: true,
                waitOnTaskId: $waitOn,
            );
        }

        return match ($role) {
            Role::ProjectManager  => $this->parsePlan($decoded, $action),
            Role::Backend         => $this->parseEngineer($decoded, $action),
            Role::Frontend        => $this->parseEngineer($decoded, $action),
            Role::Qa              => $this->parseQa($decoded, $action),
            Role::Security        => $this->parseSecurity($decoded, $action),
        };
    }

    private function parsePlan(array $d, string $action): PlanOutput
    {
        if ($action !== 'plan') {
            throw new InvalidArgumentException("PM action must be 'plan' or 'needs_clarification'; got '{$action}'.");
        }

        $items = $d['plan'] ?? null;
        if (! is_array($items) || $items === []) {
            throw new InvalidArgumentException("PM 'plan' must be a non-empty array.");
        }

        $plan = array_values(array_map(
            static fn (array $i): PlanItem => PlanItem::fromArray($i),
            $items,
        ));

        return new PlanOutput(needsClarification: false, question: null, plan: $plan);
    }

    private function parseEngineer(array $d, string $action): EngineerOutput
    {
        if ($action !== 'complete') {
            throw new InvalidArgumentException("Engineer action must be 'complete' or 'needs_clarification'; got '{$action}'.");
        }

        return new EngineerOutput(
            needsClarification: false,
            question: null,
            summary: $this->requireString($d, 'summary'),
            filesChanged: $this->stringList($d, 'files_changed'),
            notes: $this->stringList($d, 'notes'),
        );
    }

    private function parseQa(array $d, string $action): QaOutput
    {
        if ($action !== 'complete') {
            throw new InvalidArgumentException("QA action must be 'complete' or 'needs_clarification'; got '{$action}'.");
        }

        $checksRaw = $d['checks_run'] ?? [];
        if (! is_array($checksRaw)) {
            throw new InvalidArgumentException("QA 'checks_run' must be an array.");
        }
        $checks = array_values(array_map(
            static fn ($c): Check => Check::fromArray(is_array($c) ? $c : []),
            $checksRaw,
        ));

        return new QaOutput(
            needsClarification: false,
            question: null,
            status: strtolower($this->requireString($d, 'status')),
            checksRun: $checks,
            issues: $this->stringList($d, 'issues'),
        );
    }

    private function parseSecurity(array $d, string $action): SecurityOutput
    {
        if ($action !== 'complete') {
            throw new InvalidArgumentException("Security action must be 'complete' or 'needs_clarification'; got '{$action}'.");
        }

        $findingsRaw = $d['findings'] ?? [];
        if (! is_array($findingsRaw)) {
            throw new InvalidArgumentException("Security 'findings' must be an array.");
        }
        $findings = array_values(array_map(
            static fn ($f): Finding => Finding::fromArray(is_array($f) ? $f : []),
            $findingsRaw,
        ));

        return new SecurityOutput(
            needsClarification: false,
            question: null,
            status: strtolower($this->requireString($d, 'status')),
            findings: $findings,
            notes: $this->stringList($d, 'notes'),
        );
    }

    private function emptyForRole(
        Role $role,
        bool $needsClarification,
        string $question,
        bool $needsDelegation = false,
        ?Role $delegationTarget = null,
        bool $needsWait = false,
        ?string $waitOnTaskId = null,
    ): AgentOutput {
        return match ($role) {
            Role::ProjectManager => new PlanOutput(
                $needsClarification, $question, plan: [],
                needsDelegation: $needsDelegation, delegationTarget: $delegationTarget,
                needsWait: $needsWait, waitOnTaskId: $waitOnTaskId,
            ),
            Role::Backend, Role::Frontend => new EngineerOutput(
                $needsClarification, $question, summary: '', filesChanged: [], notes: [],
                needsDelegation: $needsDelegation, delegationTarget: $delegationTarget,
                needsWait: $needsWait, waitOnTaskId: $waitOnTaskId,
            ),
            Role::Qa => new QaOutput(
                $needsClarification, $question, status: '', checksRun: [], issues: [],
                needsDelegation: $needsDelegation, delegationTarget: $delegationTarget,
                needsWait: $needsWait, waitOnTaskId: $waitOnTaskId,
            ),
            Role::Security => new SecurityOutput(
                $needsClarification, $question, status: '', findings: [], notes: [],
                needsDelegation: $needsDelegation, delegationTarget: $delegationTarget,
                needsWait: $needsWait, waitOnTaskId: $waitOnTaskId,
            ),
        };
    }

    private function decode(string $raw): array
    {
        $json = $this->extractJson($raw);

        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(
                "Agent output was not valid JSON. Raw output:\n{$raw}",
                previous: $e,
            );
        }

        if (! is_array($decoded)) {
            throw new RuntimeException("Agent output JSON must be an object. Raw output:\n{$raw}");
        }

        return $decoded;
    }

    private function extractJson(string $raw): string
    {
        $trimmed = trim($raw);

        if (preg_match('/^```(?:json)?\s*(.+?)\s*```$/s', $trimmed, $m) === 1) {
            return trim($m[1]);
        }

        $start = strpos($trimmed, '{');
        $end   = strrpos($trimmed, '}');
        if ($start !== false && $end !== false && $end > $start) {
            return substr($trimmed, $start, $end - $start + 1);
        }

        return $trimmed;
    }

    private function requireString(array $d, string $key): string
    {
        $val = $d[$key] ?? null;
        if (! is_string($val) || $val === '') {
            throw new InvalidArgumentException("Output is missing required string field '{$key}'.");
        }
        return $val;
    }

    /** @return list<string> */
    private function stringList(array $d, string $key): array
    {
        $val = $d[$key] ?? [];
        if (! is_array($val)) {
            throw new InvalidArgumentException("Output field '{$key}' must be a list of strings.");
        }
        $out = [];
        foreach ($val as $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException("Output field '{$key}' must contain only strings.");
            }
            $out[] = $item;
        }
        return $out;
    }
}

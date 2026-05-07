<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use App\Agents\Role;
use InvalidArgumentException;

final class QaOutput extends AgentOutput
{
    public const STATUS_PASS = 'pass';
    public const STATUS_FAIL = 'fail';

    /**
     * @param  list<Check>   $checksRun
     * @param  list<string>  $issues
     */
    public function __construct(
        bool $needsClarification,
        ?string $question,
        public readonly string $status,
        public readonly array $checksRun,
        public readonly array $issues,
        bool $needsDelegation = false,
        ?Role $delegationTarget = null,
        bool $needsWait = false,
        ?string $waitOnTaskId = null,
    ) {
        if (! in_array($status, [self::STATUS_PASS, self::STATUS_FAIL, ''], true)) {
            throw new InvalidArgumentException("QaOutput.status must be pass|fail, got '{$status}'.");
        }
        parent::__construct($needsClarification, $question, $needsDelegation, $delegationTarget, $needsWait, $waitOnTaskId);
    }

    public function toText(): string
    {
        if ($this->needsClarification) {
            return 'Needs clarification: ' . ($this->question ?? '');
        }
        if ($this->needsDelegation) {
            return 'Delegating to ' . ($this->delegationTarget?->value ?? '?') . ': ' . ($this->question ?? '');
        }
        if ($this->needsWait) {
            return 'Waiting on ' . ($this->waitOnTaskId ?? '?') . ': ' . ($this->question ?? '');
        }

        $checks = $this->checksRun === []
            ? '(none)'
            : implode("\n", array_map(static fn (Check $c): string => "- {$c->toString()}", $this->checksRun));
        $issues = $this->issues === []
            ? '(none)'
            : implode("\n", array_map(static fn (string $i): string => "- {$i}", $this->issues));

        return "STATUS: {$this->status}\n\nChecks run:\n{$checks}\n\nIssues:\n{$issues}";
    }
}

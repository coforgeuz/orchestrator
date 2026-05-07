<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use App\Agents\Role;

/**
 * Backend / frontend result. Same shape for both — distinct DTOs would
 * just bloat the callsites. Role context is preserved by the task_run row.
 */
final class EngineerOutput extends AgentOutput
{
    /**
     * @param  list<string>  $filesChanged
     * @param  list<string>  $notes
     */
    public function __construct(
        bool $needsClarification,
        ?string $question,
        public readonly string $summary,
        public readonly array $filesChanged,
        public readonly array $notes,
        bool $needsDelegation = false,
        ?Role $delegationTarget = null,
        bool $needsWait = false,
        ?string $waitOnTaskId = null,
    ) {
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

        $files = $this->filesChanged === []
            ? '(none)'
            : implode("\n", array_map(static fn (string $f): string => "- {$f}", $this->filesChanged));
        $notes = $this->notes === []
            ? '(none)'
            : implode("\n", array_map(static fn (string $n): string => "- {$n}", $this->notes));

        return "Summary: {$this->summary}\n\nFiles changed:\n{$files}\n\nNotes:\n{$notes}";
    }
}

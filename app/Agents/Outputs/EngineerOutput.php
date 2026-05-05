<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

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
    ) {
        parent::__construct($needsClarification, $question);
    }

    public function toText(): string
    {
        if ($this->needsClarification) {
            return 'Needs clarification: ' . ($this->question ?? '');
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

<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

/**
 * Discriminated-union base for every agent's structured response.
 *
 * Each role's prompt (in .claude/skills/*.md) specifies the exact JSON
 * shape; OutputParser converts that JSON into one of these subclasses.
 * Callers branch on `needsClarification` rather than re-parsing strings.
 */
abstract class AgentOutput
{
    public function __construct(
        public readonly bool $needsClarification,
        public readonly ?string $question,
    ) {}

    /**
     * Human-readable rendering for storage on `task_runs.output` and
     * inclusion in finaliser summaries / Jira comments.
     */
    abstract public function toText(): string;
}

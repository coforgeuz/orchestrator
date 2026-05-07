<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use App\Agents\Role;

/**
 * Discriminated-union base for every agent's structured response.
 *
 * Four pause states sit alongside the role-specific payload:
 *  - needsClarification → human reply required (resume on To Do bounce-back)
 *  - needsDelegation    → another agent role required to proceed (auto-routed)
 *  - needsWait          → blocked on a sibling TaskRun in this run; pause and
 *                         resume automatically when that sibling completes
 *  - none of the above  → complete, output payload is meaningful
 */
abstract class AgentOutput
{
    public function __construct(
        public readonly bool $needsClarification,
        public readonly ?string $question,
        public readonly bool $needsDelegation = false,
        public readonly ?Role $delegationTarget = null,
        public readonly bool $needsWait = false,
        public readonly ?string $waitOnTaskId = null,
    ) {}

    abstract public function toText(): string;
}

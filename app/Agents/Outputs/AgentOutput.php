<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use App\Agents\Role;

/**
 * Discriminated-union base for every agent's structured response.
 *
 * Three pause states sit alongside the role-specific payload:
 *  - needsClarification → human reply required (resume on To Do bounce-back)
 *  - needsDelegation    → another agent role required to proceed (auto-routed)
 *  - neither            → complete, output payload is meaningful
 */
abstract class AgentOutput
{
    public function __construct(
        public readonly bool $needsClarification,
        public readonly ?string $question,
        public readonly bool $needsDelegation = false,
        public readonly ?Role $delegationTarget = null,
    ) {}

    abstract public function toText(): string;
}

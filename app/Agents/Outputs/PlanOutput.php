<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use App\Agents\PlanItem;
use App\Agents\Role;

/**
 * PM result. Either a plan (list of typed PlanItems) or a clarification
 * request that pauses the run before any subtask is dispatched.
 */
final class PlanOutput extends AgentOutput
{
    /**
     * @param  list<PlanItem>  $plan
     */
    public function __construct(
        bool $needsClarification,
        ?string $question,
        public readonly array $plan,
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
            return 'PM needs clarification: ' . ($this->question ?? '');
        }

        $lines = array_map(
            static fn (PlanItem $i): string => sprintf(
                '- %s (%s) — %s [depends_on: %s]',
                $i->id,
                $i->role->value,
                $i->title,
                $i->dependsOn === [] ? 'none' : implode(', ', $i->dependsOn),
            ),
            $this->plan,
        );

        return "Plan (" . count($this->plan) . " subtasks):\n" . implode("\n", $lines);
    }
}

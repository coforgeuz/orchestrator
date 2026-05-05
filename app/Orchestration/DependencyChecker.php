<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Models\TaskRun;

/**
 * Pure check: are this task's declared dependencies satisfied? Lifted out
 * of RunAgentTask so the rule is unit-testable in isolation, and so a
 * future scheduler can reuse it.
 */
final class DependencyChecker
{
    public function isReady(TaskRun $task): bool
    {
        $deps = $task->depends_on ?? [];

        if ($deps === []) {
            return true;
        }

        // Block if any sibling we depend on isn't completed yet. A failed
        // dependency also blocks — the orchestrator can decide later
        // whether to mark the dependent failed too; the policy here is
        // "wait, don't run on shaky upstream output".
        return ! $task->run
            ->tasks()
            ->whereIn('task_id', $deps)
            ->where('status', '!=', TaskRun::STATUS_COMPLETED)
            ->exists();
    }
}

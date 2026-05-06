<?php

declare(strict_types=1);

namespace App\Orchestration\Contracts;

use App\Models\Project;
use App\Models\Run;
use App\Tasks\TaskItem;

interface TaskOrchestrator
{
    public function startForTask(TaskItem $task, bool $returned, Project $project): Run;

    /**
     * Reconcile a paused run whose ticket has been resolved (moved to a
     * terminal/done status) outside of ai-team. Strips agent labels,
     * clears the assignee, and marks the run completed locally so it
     * stops appearing as in-flight.
     */
    public function abortRunForExternalDone(Run $run, Project $project): void;
}

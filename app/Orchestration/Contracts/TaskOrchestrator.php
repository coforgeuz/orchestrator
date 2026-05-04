<?php

declare(strict_types=1);

namespace App\Orchestration\Contracts;

use App\Models\Run;
use App\Tasks\TaskItem;

/**
 * Narrow port the poller talks to. Lets tests substitute a capturing fake
 * for the real Orchestrator, and lets a future scheduler swap in a
 * differently-shaped implementation without touching the poller.
 */
interface TaskOrchestrator
{
    public function startForTask(TaskItem $task, bool $returned): Run;
}

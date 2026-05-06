<?php

declare(strict_types=1);

namespace App\Orchestration\Contracts;

use App\Models\Project;
use App\Models\Run;
use App\Tasks\TaskItem;

interface TaskOrchestrator
{
    public function startForTask(TaskItem $task, bool $returned, Project $project): Run;
}

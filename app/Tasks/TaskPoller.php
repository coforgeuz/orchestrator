<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Models\Project;
use App\Models\SeenTask;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Support\AiTeamLog;
use App\Tasks\Contracts\TrackerRegistry;
use Throwable;

/**
 * One polling pass: iterate every enabled Project, ask its tracker for
 * the open queue, classify each task as NEW or RETURNED based on the
 * persisted change fingerprint, and hand the dispatch to the orchestrator.
 * Per-tick state lives only in the seen_tasks table.
 */
final class TaskPoller
{
    public function __construct(
        private readonly TrackerRegistry $trackers,
        private readonly TaskOrchestrator $orchestrator,
    ) {}

    public function tick(): int
    {
        $dispatched = 0;

        $projects = Project::query()
            ->where('enabled', true)
            ->with('trackerConfig')
            ->orderBy('id')
            ->get();

        foreach ($projects as $project) {
            try {
                $dispatched += $this->tickProject($project);
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] poll error for project {$project->name}: {$e->getMessage()}", [
                    'project_id' => $project->id,
                    'exception'  => $e::class,
                ]);
            }
        }

        return $dispatched;
    }

    private function tickProject(Project $project): int
    {
        $tracker = $this->trackers->for($project);
        $trackerName = $tracker->name();
        $count = 0;

        foreach ($tracker->searchOpenTasks() as $task) {
            $row = SeenTask::firstOrNew([
                'tracker' => $trackerName . ':' . $project->id,
                'task_id' => $task->id,
            ]);

            if ($row->exists && $row->change_fingerprint === $task->changeFingerprint) {
                continue;
            }

            $returned = $row->exists;

            AiTeamLog::info('[ai-team] poller picked up task', [
                'project'  => $project->name,
                'tracker'  => $trackerName,
                'task_id'  => $task->id,
                'title'    => $task->title,
                'returned' => $returned,
            ]);

            $this->orchestrator->startForTask($task, $returned, $project);

            $row->change_fingerprint = $task->changeFingerprint;
            $row->save();

            $count++;
        }

        return $count;
    }
}

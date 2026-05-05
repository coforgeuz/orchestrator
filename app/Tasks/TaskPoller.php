<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Models\SeenTask;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Support\AiTeamLog;
use App\Tasks\Contracts\TaskTracker;

/**
 * One polling pass: fetches the active tracker's open queue, classifies
 * each task as NEW or RETURNED based on the persisted change fingerprint,
 * and hands the dispatch to the orchestrator. Stateless across ticks
 * apart from the seen_tasks table.
 *
 * Tracker-agnostic — every concept lives on TaskItem and the active
 * TaskTracker. Swapping in Trello or ClickUp is a config change, not a
 * code change here.
 */
final class TaskPoller
{
    public function __construct(
        private readonly TaskTracker $tracker,
        private readonly TaskOrchestrator $orchestrator,
    ) {}

    public function tick(): int
    {
        $dispatched = 0;
        $tracker = $this->tracker->name();

        AiTeamLog::debug('[ai-team] poller tick begin', ['tracker' => $tracker]);

        foreach ($this->tracker->searchOpenTasks() as $task) {
            $row = SeenTask::firstOrNew([
                'tracker' => $tracker,
                'task_id' => $task->id,
            ]);

            if ($row->exists && $row->change_fingerprint === $task->changeFingerprint) {
                AiTeamLog::debug('[ai-team] poller skip (unchanged)', [
                    'tracker' => $tracker,
                    'task_id' => $task->id,
                ]);
                continue;
            }

            $returned = $row->exists;

            AiTeamLog::info('[ai-team] poller picked up task', [
                'tracker'  => $tracker,
                'task_id'  => $task->id,
                'title'    => $task->title,
                'assignee' => $task->assignee,
                'priority' => $task->priority,
                'returned' => $returned,
            ]);

            $this->orchestrator->startForTask($task, $returned);

            $row->change_fingerprint = $task->changeFingerprint;
            $row->save();

            $dispatched++;
        }

        AiTeamLog::debug('[ai-team] poller tick end', [
            'tracker'    => $tracker,
            'dispatched' => $dispatched,
        ]);

        return $dispatched;
    }
}

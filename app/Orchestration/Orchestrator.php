<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Agents\Roles\ProjectManagerAgent;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Orchestration\Jobs\RunAgentTask;
use App\Support\AiTeamLog;
use App\Support\ProjectResolver;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Coordinates the full per-issue execution: resolve the working directory,
 * run the PM synchronously to get a plan, persist the plan as TaskRun
 * rows, and dispatch the worker jobs. Each worker self-checks its
 * dependencies via RunAgentTask, so the orchestrator never has to do
 * topological scheduling itself.
 */
final class Orchestrator implements TaskOrchestrator
{
    public function __construct(
        private readonly AgentFactory $agents,
        private readonly ProjectResolver $projects,
        private readonly PromptComposer $prompts,
        private readonly TrackerRegistry $trackers,
        private readonly DependencyChecker $deps,
    ) {}

    public function startForTask(TaskItem $task, bool $returned): Run
    {
        $workingDir = $this->projects->resolve($task->projectId);

        // If a paused run exists for this issue, the human has now replied
        // and bumped the task back into our queue — resume that run rather
        // than re-planning from scratch.
        if ($returned) {
            $paused = Run::where('issue_key', $task->id)
                ->where('status', Run::STATUS_PAUSED)
                ->orderByDesc('created_at')
                ->first();

            if ($paused !== null) {
                return $this->resumePausedRun($paused, $task, $workingDir);
            }
        }

        // For returned tasks, only feed the PM the comments added since the
        // previous run started — older comments were already addressed.
        $sinceComments = $returned
            ? Run::where('issue_key', $task->id)
                ->orderByDesc('created_at')
                ->first()?->created_at
            : null;

        AiTeamLog::info('[ai-team] run starting', [
            'tracker'        => $task->tracker,
            'issue_key'      => $task->id,
            'project_id'     => $task->projectId,
            'title'          => $task->title,
            'returned'       => $returned,
            'working_dir'    => $workingDir,
            'since_comments' => $sinceComments?->toIso8601String(),
        ]);

        $tracker = $this->trackers->get($task->tracker);
        $inProgress = (string) config('trackers.statuses.in_progress', 'In Progress');

        try {
            $tracker->transition($task->id, $inProgress);
            AiTeamLog::info('[ai-team] task transitioned', [
                'issue_key' => $task->id,
                'to_status' => $inProgress,
            ]);

            try {
                $tracker->addComment(
                    $task->id,
                    "ai-team picked up this task and moved it to {$inProgress}.",
                    Role::ProjectManager,
                );
                AiTeamLog::info('[ai-team] transition comment posted', [
                    'issue_key' => $task->id,
                    'to_status' => $inProgress,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning(
                    "[ai-team] failed to post {$inProgress} comment on {$task->id}: {$e->getMessage()}",
                    ['issue_key' => $task->id, 'exception' => $e::class]
                );
            }

            // PM owns intake — assign so the Jira UI reflects who's
            // currently responsible. Best-effort: ignore failures.
            try {
                $tracker->assign($task->id, Role::ProjectManager, Role::ProjectManager);
                AiTeamLog::info('[ai-team] intake assigned to pm', [
                    'issue_key' => $task->id,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning(
                    "[ai-team] failed to assign {$task->id} to pm: {$e->getMessage()}",
                    ['issue_key' => $task->id, 'exception' => $e::class]
                );
            }
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to transition {$task->id} to {$inProgress}: {$e->getMessage()}", [
                'issue_key' => $task->id,
                'exception' => $e::class,
            ]);
        }

        $run = Run::create([
            'issue_key'     => $task->id,
            'working_dir'   => $workingDir,
            'issue_payload' => [
                'id'          => $task->id,
                'projectId'   => $task->projectId,
                'title'       => $task->title,
                'description' => $task->description,
                'type'        => $task->type,
                'priority'    => $task->priority,
                'assignee'    => $task->assignee,
                'tracker'     => $task->tracker,
                'comments'    => array_map(
                    static fn ($c): array => [
                        'author'    => $c->author,
                        'createdAt' => $c->createdAt,
                        'body'      => $c->body,
                    ],
                    $task->comments,
                ),
            ],
            'status' => Run::STATUS_RUNNING,
        ]);

        $pm = $this->agents->make('pm');
        if (! $pm instanceof ProjectManagerAgent) {
            throw new RuntimeException('Configured pm role must extend ProjectManagerAgent.');
        }

        AiTeamLog::info('[ai-team] PM planning', [
            'run_id'    => $run->id,
            'issue_key' => $task->id,
            'driver'    => $pm->driverName(),
        ]);

        $planResult = $pm->plan(
            $this->prompts->forProjectManager($task, $returned, $sinceComments),
            $workingDir,
        );

        if ($planResult->needsClarification) {
            return $this->pausePmForClarification($run, $task, $planResult->question ?? '');
        }

        $items = $planResult->plan;

        AiTeamLog::info('[ai-team] PM produced plan', [
            'run_id'     => $run->id,
            'issue_key'  => $task->id,
            'task_count' => count($items),
            'tasks'      => array_map(
                static fn ($i): array => [
                    'task_id'    => $i->id,
                    'role'       => $i->role->value,
                    'title'      => $i->title,
                    'depends_on' => $i->dependsOn,
                ],
                $items,
            ),
        ]);

        DB::transaction(function () use ($run, $items): void {
            $run->update(['plan' => array_map(static fn ($i) => $i->toArray(), $items)]);

            foreach ($items as $item) {
                TaskRun::create([
                    'run_id'      => $run->id,
                    'task_id'     => $item->id,
                    'role'        => $item->role,
                    'title'       => $item->title,
                    'description' => $item->description,
                    'depends_on'  => $item->dependsOn,
                ]);
            }

            AgentMessage::create([
                'run_id' => $run->id,
                'author' => 'pm',
                'body'   => 'Plan: ' . json_encode($run->plan, JSON_PRETTY_PRINT),
            ]);
        });

        foreach ($run->tasks()->get() as $taskRun) {
            AiTeamLog::info('[ai-team] PM delegated subtask', [
                'run_id'      => $run->id,
                'issue_key'   => $run->issue_key,
                'task_run_id' => $taskRun->id,
                'task_id'     => $taskRun->task_id,
                'role'        => $taskRun->role,
                'title'       => $taskRun->title,
                'depends_on'  => $taskRun->depends_on,
            ]);

            // Trigger-based dispatch: only kick tasks whose deps are
            // satisfied right now. Each completing worker will dispatch
            // its own dependents. This avoids the release-and-retry loop
            // burning through $tries while upstream agents take minutes.
            if ($this->deps->isReady($taskRun)) {
                RunAgentTask::dispatch($taskRun->id);
            }
        }

        return $run->refresh();
    }

    private function resumePausedRun(Run $run, TaskItem $task, string $workingDir): Run
    {
        // Refresh comments on the run so the resumed worker sees the human
        // reply when its prompt is re-composed.
        $payload = $run->issue_payload ?? [];
        $payload['comments'] = array_map(
            static fn ($c): array => [
                'author'    => $c->author,
                'createdAt' => $c->createdAt,
                'body'      => $c->body,
            ],
            $task->comments,
        );

        $run->update([
            'status'        => Run::STATUS_RUNNING,
            'issue_payload' => $payload,
            'working_dir'   => $workingDir,
        ]);

        $tracker = $this->trackers->get($task->tracker);
        $inProgress = (string) config('trackers.statuses.in_progress', 'In Progress');

        try {
            $tracker->transition($task->id, $inProgress);
            $tracker->addComment(
                $task->id,
                "ai-team resuming this task after clarification — moved to {$inProgress}.",
                Role::ProjectManager,
            );
            AiTeamLog::info('[ai-team] resume transition + comment posted', [
                'issue_key' => $task->id,
                'to_status' => $inProgress,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to transition on resume {$task->id}: {$e->getMessage()}", [
                'issue_key' => $task->id,
                'exception' => $e::class,
            ]);
        }

        // PM-paused: no task_runs yet → re-run the PM with the new comments.
        if ($run->tasks()->count() === 0) {
            AiTeamLog::info('[ai-team] resuming PM after clarification', [
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
            ]);
            return $this->planAndDispatch($run, $task, $workingDir, returned: true);
        }

        $awaiting = $run->tasks()
            ->where('status', TaskRun::STATUS_AWAITING_CLARIFICATION)
            ->get();

        AiTeamLog::info('[ai-team] resuming paused run', [
            'run_id'         => $run->id,
            'issue_key'      => $run->issue_key,
            'awaiting_count' => $awaiting->count(),
        ]);

        // Two passes so isReady() sees the post-reset state for every task.
        foreach ($awaiting as $taskRun) {
            $taskRun->update([
                'status'      => TaskRun::STATUS_PENDING,
                'started_at'  => null,
                'finished_at' => null,
            ]);
        }

        foreach ($awaiting->fresh() as $taskRun) {
            if (! $this->deps->isReady($taskRun)) {
                AiTeamLog::debug('[ai-team] resume waiting for upstream', [
                    'run_id'      => $run->id,
                    'task_run_id' => $taskRun->id,
                    'task_id'     => $taskRun->task_id,
                    'depends_on'  => $taskRun->depends_on,
                ]);
                continue;
            }

            AiTeamLog::info('[ai-team] re-dispatching awaiting subtask', [
                'run_id'      => $run->id,
                'task_run_id' => $taskRun->id,
                'task_id'     => $taskRun->task_id,
                'role'        => $taskRun->role,
            ]);

            RunAgentTask::dispatch($taskRun->id);
        }

        return $run->refresh();
    }

    private function pausePmForClarification(Run $run, TaskItem $task, string $question): Run
    {
        $tracker = $this->trackers->get($task->tracker);
        $body = "[PM] Clarification requested before planning {$task->id}:\n\n{$question}\n\n"
              . 'Reply on this task and move it back to To Do to resume.';

        try {
            $tracker->addComment($task->id, $body, Role::ProjectManager);
            AiTeamLog::info('[ai-team] PM clarification posted', [
                'run_id'    => $run->id,
                'issue_key' => $task->id,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to post PM clarification on {$task->id}: {$e->getMessage()}", [
                'run_id'    => $run->id,
                'exception' => $e::class,
            ]);
        }

        $run->update(['status' => Run::STATUS_PAUSED]);

        AgentMessage::create([
            'run_id' => $run->id,
            'author' => 'pm',
            'body'   => "Run paused: PM requested clarification.\n\n{$question}",
        ]);

        AiTeamLog::info('[ai-team] run paused for PM clarification', [
            'run_id'    => $run->id,
            'issue_key' => $run->issue_key,
        ]);

        return $run->refresh();
    }

    /**
     * Extracted so resumePausedRun can re-enter the planning phase without
     * duplicating the PM-call → DB-write → dispatch sequence.
     */
    private function planAndDispatch(Run $run, TaskItem $task, string $workingDir, bool $returned): Run
    {
        $sinceComments = $returned
            ? Run::where('issue_key', $task->id)
                ->where('id', '!=', $run->id)
                ->orderByDesc('created_at')
                ->first()?->created_at
            : null;

        $pm = $this->agents->make('pm');
        if (! $pm instanceof ProjectManagerAgent) {
            throw new RuntimeException('Configured pm role must extend ProjectManagerAgent.');
        }

        $planResult = $pm->plan(
            $this->prompts->forProjectManager($task, $returned, $sinceComments),
            $workingDir,
        );

        if ($planResult->needsClarification) {
            return $this->pausePmForClarification($run, $task, $planResult->question ?? '');
        }

        $items = $planResult->plan;

        AiTeamLog::info('[ai-team] PM produced plan', [
            'run_id'     => $run->id,
            'issue_key'  => $task->id,
            'task_count' => count($items),
        ]);

        DB::transaction(function () use ($run, $items): void {
            $run->update(['plan' => array_map(static fn ($i) => $i->toArray(), $items)]);
            foreach ($items as $item) {
                TaskRun::create([
                    'run_id'      => $run->id,
                    'task_id'     => $item->id,
                    'role'        => $item->role,
                    'title'       => $item->title,
                    'description' => $item->description,
                    'depends_on'  => $item->dependsOn,
                ]);
            }
            AgentMessage::create([
                'run_id' => $run->id,
                'author' => 'pm',
                'body'   => 'Plan: ' . json_encode($run->plan, JSON_PRETTY_PRINT),
            ]);
        });

        foreach ($run->tasks()->get() as $taskRun) {
            if ($this->deps->isReady($taskRun)) {
                RunAgentTask::dispatch($taskRun->id);
            }
        }

        return $run->refresh();
    }
}

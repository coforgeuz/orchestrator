<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\Agents\AgentFactory;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\DependencyChecker;
use App\Orchestration\PromptComposer;
use App\Support\AiTeamLog;
use App\Tasks\TaskComment;
use App\Tasks\TaskItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Runs a single subtask. The worker is responsible for waiting on its
 * dependencies (release-and-retry) and for dispatching the finalizer
 * once it's the last task to finish.
 */
final class RunAgentTask implements ShouldQueue
{
    use Dispatchable, Queueable, InteractsWithQueue, SerializesModels;

    public int $tries = 60;

    public function __construct(
        public readonly int $taskRunId,
    ) {}

    public function handle(
        AgentFactory $agents,
        PromptComposer $composer,
        DependencyChecker $deps,
    ): void {
        /** @var TaskRun|null $task */
        $task = TaskRun::find($this->taskRunId);

        if ($task === null || $task->status !== TaskRun::STATUS_PENDING) {
            AiTeamLog::debug('[ai-team] worker skip (not pending)', [
                'task_run_id' => $this->taskRunId,
                'status'      => $task?->status,
            ]);
            return;
        }

        if (! $deps->isReady($task)) {
            AiTeamLog::debug('[ai-team] worker waiting on dependencies', [
                'run_id'      => $task->run_id,
                'task_run_id' => $task->id,
                'task_id'     => $task->task_id,
                'role'        => $task->role,
                'depends_on'  => $task->depends_on,
            ]);
            $this->release(5);
            return;
        }

        AiTeamLog::info('[ai-team] worker took task', [
            'run_id'      => $task->run_id,
            'issue_key'   => $task->run->issue_key,
            'task_run_id' => $task->id,
            'task_id'     => $task->task_id,
            'role'        => $task->role,
            'title'       => $task->title,
        ]);

        $task->update([
            'status'     => TaskRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        try {
            $run = $task->run;
            $item = $this->reconstructTaskItem($run);
            $agent = $agents->make($task->role);

            AiTeamLog::info('[ai-team] worker executing agent', [
                'run_id'      => $run->id,
                'task_run_id' => $task->id,
                'task_id'     => $task->task_id,
                'role'        => $task->role,
                'driver'      => $agent->driverName(),
                'working_dir' => $run->working_dir,
            ]);

            $output = $agent->execute(
                userPrompt: $composer->forWorker($item, $run, $task),
                workingDirectory: $run->working_dir,
            );

            AgentMessage::create([
                'run_id'      => $run->id,
                'task_run_id' => $task->id,
                'author'      => $task->role,
                'body'        => $output,
            ]);

            $task->update([
                'status'      => TaskRun::STATUS_COMPLETED,
                'output'      => $output,
                'finished_at' => now(),
            ]);

            AiTeamLog::info('[ai-team] worker completed task', [
                'run_id'        => $run->id,
                'task_run_id'   => $task->id,
                'task_id'       => $task->task_id,
                'role'          => $task->role,
                'output_length' => strlen($output),
                'duration_ms'   => $task->started_at
                    ? (int) (now()->diffInMilliseconds($task->started_at))
                    : null,
            ]);
        } catch (Throwable $e) {
            $task->update([
                'status'      => TaskRun::STATUS_FAILED,
                'output'      => '[' . $e::class . '] ' . $e->getMessage(),
                'finished_at' => now(),
            ]);

            AiTeamLog::error('[ai-team] worker failed task', [
                'run_id'      => $task->run_id,
                'task_run_id' => $task->id,
                'task_id'     => $task->task_id,
                'role'        => $task->role,
                'exception'   => $e::class,
                'message'     => $e->getMessage(),
            ]);

            throw $e;
        }

        $this->maybeFinalise($task->run);
    }

    private function maybeFinalise(Run $run): void
    {
        $remaining = $run->tasks()
            ->whereNotIn('status', [TaskRun::STATUS_COMPLETED, TaskRun::STATUS_FAILED])
            ->exists();

        if (! $remaining) {
            AiTeamLog::info('[ai-team] all subtasks done, dispatching finaliser', [
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
            ]);
            FinalizeRun::dispatch($run->id);
        }
    }

    /**
     * Rehydrate a TaskItem from runs.issue_payload. Persisting the payload
     * at run start avoids re-fetching from the tracker every time a
     * worker job runs.
     */
    private function reconstructTaskItem(Run $run): TaskItem
    {
        $p = $run->issue_payload ?? [];

        return new TaskItem(
            id: (string) ($p['id'] ?? $run->issue_key),
            projectId: (string) ($p['projectId'] ?? ''),
            title: (string) ($p['title'] ?? ''),
            description: (string) ($p['description'] ?? ''),
            type: (string) ($p['type'] ?? ''),
            priority: (string) ($p['priority'] ?? ''),
            assignee: (string) ($p['assignee'] ?? ''),
            status: '',
            changeFingerprint: '',
            comments: array_map(
                static fn (array $c): TaskComment => new TaskComment(
                    author: (string) ($c['author'] ?? ''),
                    createdAt: (string) ($c['createdAt'] ?? ''),
                    body: (string) ($c['body'] ?? ''),
                ),
                array_values((array) ($p['comments'] ?? [])),
            ),
            tracker: (string) ($p['tracker'] ?? 'jira'),
        );
    }
}

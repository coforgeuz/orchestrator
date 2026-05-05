<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\DependencyChecker;
use App\Orchestration\PromptComposer;
use App\Support\AiTeamLog;
use App\Tasks\Contracts\TrackerRegistry;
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

    /**
     * Per-job worker timeout (seconds). Long because shelling out to
     * claude/gemini CLIs routinely takes minutes. Must be < the queue
     * connection's retry_after, otherwise the queue requeues the job
     * mid-run and the worker SIGTERMs the process ("zsh: killed").
     *
     * Set via env in the constructor so AI_TEAM_JOB_TIMEOUT is honoured.
     */
    public int $timeout;

    public function __construct(
        public readonly int $taskRunId,
    ) {
        $this->timeout = (int) env('AI_TEAM_JOB_TIMEOUT', 1800);
    }

    public function handle(
        AgentFactory $agents,
        PromptComposer $composer,
        DependencyChecker $deps,
        TrackerRegistry $trackers,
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

            if (($question = $this->extractClarification($output)) !== null) {
                $this->pauseForClarification($task, $run, $output, $question, $trackers);
                return;
            }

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
                'output'        => $this->truncateOutput($output),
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
     * Detect the [NEEDS_CLARIFICATION]…[/NEEDS_CLARIFICATION] envelope the
     * system prompts teach. Tolerant of leading/trailing whitespace and
     * the closing tag being optional. Returns the question text only.
     */
    private function extractClarification(string $output): ?string
    {
        if (preg_match('/\[NEEDS_CLARIFICATION\](.*?)(?:\[\/NEEDS_CLARIFICATION\]|$)/is', $output, $m) !== 1) {
            return null;
        }
        $q = trim($m[1]);
        return $q === '' ? null : $q;
    }

    private function pauseForClarification(
        TaskRun $task,
        Run $run,
        string $output,
        string $question,
        TrackerRegistry $trackers,
    ): void {
        $role = Role::from($task->role);
        $prefix = $role->commentPrefix();
        $body = "{$prefix} Clarification requested for subtask {$task->task_id} ({$task->title}):\n\n{$question}\n\n"
              . 'Reply on this task and move it back to To Do to resume.';

        try {
            $trackerName = (string) data_get($run->issue_payload, 'tracker', 'jira');
            $trackers->get($trackerName)->addComment($run->issue_key, $body);
            AiTeamLog::info('[ai-team] clarification posted', [
                'run_id'      => $run->id,
                'issue_key'   => $run->issue_key,
                'task_run_id' => $task->id,
                'role'        => $task->role,
                'prefix'      => $prefix,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to post clarification on {$run->issue_key}: {$e->getMessage()}",
                ['run_id' => $run->id, 'task_run_id' => $task->id, 'exception' => $e::class]
            );
        }

        $task->update([
            'status'      => TaskRun::STATUS_AWAITING_CLARIFICATION,
            'output'      => $output,
            'finished_at' => null,
        ]);

        // Cascade-pause: any sibling that hasn't finished yet would otherwise
        // burn through its retry budget on dep-checks while we wait for the
        // human. Running tasks are left alone — they'll finish on their own.
        $run->tasks()
            ->where('id', '!=', $task->id)
            ->whereNotIn('status', [
                TaskRun::STATUS_COMPLETED,
                TaskRun::STATUS_FAILED,
                TaskRun::STATUS_RUNNING,
            ])
            ->update(['status' => TaskRun::STATUS_AWAITING_CLARIFICATION]);

        $run->update(['status' => Run::STATUS_PAUSED]);

        AgentMessage::create([
            'run_id'      => $run->id,
            'task_run_id' => $task->id,
            'author'      => 'system',
            'body'        => "Run paused: {$task->role} requested clarification.\n\n{$question}",
        ]);

        AiTeamLog::info('[ai-team] run paused for clarification', [
            'run_id'      => $run->id,
            'issue_key'   => $run->issue_key,
            'task_run_id' => $task->id,
            'role'        => $task->role,
        ]);
    }

    /**
     * Cap agent output in log entries so a 100KB diff doesn't drown the
     * log file. The full output is still persisted on the task_runs row.
     */
    private function truncateOutput(string $output): string
    {
        $max = (int) env('AI_TEAM_LOG_OUTPUT_MAX', 4000);
        if ($max <= 0 || strlen($output) <= $max) {
            return $output;
        }

        return substr($output, 0, $max) . "\n…[truncated " . (strlen($output) - $max) . ' bytes]';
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

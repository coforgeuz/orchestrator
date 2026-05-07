<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\Agents\AgentFactory;
use App\Agents\Outputs\OutputParser;
use App\Agents\Role;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\DependencyChecker;
use App\Orchestration\PromptComposer;
use App\Support\AiTeamLog;
use App\Support\ProjectResolver;
use App\Support\Settings;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskComment;
use App\Tasks\TaskItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

final class RunAgentTask implements ShouldQueue
{
    use Dispatchable, Queueable, InteractsWithQueue, SerializesModels;

    public int $tries = 120;

    public int $timeout;

    public function __construct(
        public readonly int $taskRunId,
    ) {
        $this->timeout = Settings::int('job_timeout', 1800);
    }

    public function handle(
        AgentFactory $agents,
        PromptComposer $composer,
        DependencyChecker $deps,
        TrackerRegistry $trackers,
        OutputParser $parser,
        ProjectResolver $projects,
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
            $this->release(30);
            return;
        }

        $run = $task->run;
        $project = $run->project;
        if ($project === null) {
            throw new RuntimeException("Run {$run->id} has no project — cannot resolve agents/tracker.");
        }

        // Honor a stop request placed on the run before this task started.
        if ($run->stop_requested_at !== null) {
            $task->update([
                'status'      => TaskRun::STATUS_FAILED,
                'output'      => 'Stopped by operator before starting.',
                'finished_at' => now(),
            ]);
            AiTeamLog::info('[ai-team] worker skipped — run stopped', [
                'action'      => 'agent.stopped',
                'run_id'      => $run->id,
                'task_run_id' => $task->id,
                'role'        => $task->role,
            ]);
            return;
        }

        AiTeamLog::info('[ai-team] worker took task', [
            'action'      => 'agent.took_task',
            'run_id'      => $run->id,
            'issue_key'   => $run->issue_key,
            'task_run_id' => $task->id,
            'task_id'     => $task->task_id,
            'role'        => $task->role,
            'title'       => $task->title,
        ]);

        $task->update([
            'status'     => TaskRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        $this->claimTicket($run, Role::from($task->role), $trackers);

        try {
            $item = $this->reconstructTaskItem($run);
            $agentModel = $agents->resolveModel($project, $task->role);
            $agent = $agents->build($project, $agentModel);

            // Resolve the working dir from the worker's own attached path
            // (each worker may operate on a different path within the project).
            // Path-less agents (e.g. delegation-only PM) get a null cwd —
            // their CLI driver runs in the app process directory.
            $workingDir = $projects->resolveForAgent($project, $agentModel);

            AiTeamLog::info('[ai-team] worker executing agent', [
                'action'      => 'agent.executing',
                'run_id'      => $run->id,
                'issue_key'   => $run->issue_key,
                'task_run_id' => $task->id,
                'task_id'     => $task->task_id,
                'role'        => $task->role,
                'driver'      => $agent->driverName(),
                'working_dir' => $workingDir,
            ]);

            $rawOutput = $agent->execute(
                userPrompt: $composer->forWorker($item, $run, $task, $workingDir),
                workingDirectory: $workingDir,
                onProcessStarted: function (int $pid) use ($task): void {
                    // Record the spawned CLI's PID so a Stop Run action
                    // can SIGTERM it. Best-effort — the row may have been
                    // updated/deleted in the meantime.
                    $task->forceFill(['cli_pid' => $pid])->saveQuietly();
                },
            );

            AgentMessage::create([
                'run_id'      => $run->id,
                'task_run_id' => $task->id,
                'author'      => $task->role,
                'body'        => $rawOutput,
            ]);

            $role = Role::from($task->role);
            $parsed = $parser->parse($role, $rawOutput);

            if ($parsed->needsClarification) {
                $this->pauseForClarification($task, $run, $rawOutput, (string) $parsed->question, $trackers);
                return;
            }

            if ($parsed->needsDelegation && $parsed->delegationTarget !== null) {
                $this->pauseForDelegation($task, $run, $rawOutput, $parsed->delegationTarget, (string) $parsed->question, $trackers);
                return;
            }

            $renderedOutput = $parsed->toText();

            $task->update([
                'status'      => TaskRun::STATUS_COMPLETED,
                'output'      => $renderedOutput,
                'cli_pid'     => null,
                'finished_at' => now(),
            ]);

            AiTeamLog::info('[ai-team] worker completed task', [
                'action'        => 'agent.completed',
                'run_id'        => $run->id,
                'issue_key'     => $run->issue_key,
                'task_run_id'   => $task->id,
                'task_id'       => $task->task_id,
                'role'          => $task->role,
                'output_length' => strlen($renderedOutput),
                'output'        => $this->truncateOutput($renderedOutput),
            ]);

            $this->postCompletionComment($task, $run, $role, $renderedOutput, $trackers);

            // If this TaskRun is itself a delegate (was kicked off because
            // an upstream agent delegated to this role), don't fan out or
            // finalise — instead, hand the ticket back to the delegator.
            if ($task->delegated_from_task_run_id !== null) {
                $this->returnToDelegator($task, $run, $trackers);
                return;
            }

            $this->dispatchReadyDependents($task, $deps);
        } catch (Throwable $e) {
            $task->update([
                'status'      => TaskRun::STATUS_FAILED,
                'output'      => '[' . $e::class . '] ' . $e->getMessage(),
                'cli_pid'     => null,
                'finished_at' => now(),
            ]);

            AiTeamLog::error('[ai-team] worker failed task', [
                'action'      => 'agent.failed',
                'run_id'      => $task->run_id,
                'issue_key'   => $task->run?->issue_key,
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

    private function dispatchReadyDependents(TaskRun $justFinished, DependencyChecker $deps): void
    {
        $candidates = TaskRun::where('run_id', $justFinished->run_id)
            ->where('id', '!=', $justFinished->id)
            ->where('status', TaskRun::STATUS_PENDING)
            ->get();

        foreach ($candidates as $dep) {
            $depList = $dep->depends_on ?? [];
            if (! in_array($justFinished->task_id, $depList, true)) continue;
            if (! $deps->isReady($dep)) continue;

            self::dispatch($dep->id);
        }
    }

    private function claimTicket(Run $run, Role $worker, TrackerRegistry $trackers): void
    {
        $project = $run->project;
        if ($project === null) return;

        try {
            $trackers->for($project)->assign($run->issue_key, $worker, $worker);
            AiTeamLog::info("[ai-team] ticket claimed by {$worker->value}", [
                'action'    => 'task.assigned',
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
                'role'      => $worker->value,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to claim {$run->issue_key} as {$worker->value}: {$e->getMessage()}",
                [
                    'action'    => 'task.assign.failed',
                    'run_id'    => $run->id,
                    'issue_key' => $run->issue_key,
                    'role'      => $worker->value,
                    'exception' => $e::class,
                ]
            );
        }
    }

    private function postCompletionComment(
        TaskRun $task,
        Run $run,
        Role $role,
        string $output,
        TrackerRegistry $trackers,
    ): void {
        $project = $run->project;
        if ($project === null) return;

        $prefix = $role->commentPrefix();
        $body = "{$prefix} Subtask {$task->task_id} ({$task->title}) — done.\n\n{$output}";

        try {
            $trackers->for($project)->addComment($run->issue_key, $body, $role);
            AiTeamLog::info("[ai-team] completion comment posted by {$role->value}", [
                'action'      => 'comment.posted',
                'run_id'      => $run->id,
                'issue_key'   => $run->issue_key,
                'task_run_id' => $task->id,
                'role'        => $role->value,
                'preview'     => mb_substr($body, 0, 200),
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to post completion comment on {$run->issue_key}: {$e->getMessage()}",
                [
                    'action'      => 'comment.failed',
                    'run_id'      => $run->id,
                    'issue_key'   => $run->issue_key,
                    'task_run_id' => $task->id,
                    'role'        => $role->value,
                    'exception'   => $e::class,
                ]
            );
        }
    }

    private function maybeFinalise(Run $run): void
    {
        $remaining = $run->tasks()
            ->whereNotIn('status', [TaskRun::STATUS_COMPLETED, TaskRun::STATUS_FAILED])
            ->exists();

        if (! $remaining) {
            AiTeamLog::info('[ai-team] all subtasks done, dispatching finaliser', [
                'action'    => 'run.finalising',
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
            ]);
            FinalizeRun::dispatch($run->id);
        }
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
            $project = $run->project;
            if ($project !== null) {
                $trackers->for($project)->addComment($run->issue_key, $body, $role);
            }
            AiTeamLog::info("[ai-team] clarification requested by {$role->value}", [
                'action'      => 'clarification.requested',
                'run_id'      => $run->id,
                'issue_key'   => $run->issue_key,
                'task_run_id' => $task->id,
                'role'        => $role->value,
                'question'    => mb_substr($question, 0, 500),
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to post clarification on {$run->issue_key}: {$e->getMessage()}",
                [
                    'action'      => 'comment.failed',
                    'run_id'      => $run->id,
                    'issue_key'   => $run->issue_key,
                    'task_run_id' => $task->id,
                    'role'        => $role->value,
                    'exception'   => $e::class,
                ]
            );
        }

        $task->update([
            'status'      => TaskRun::STATUS_AWAITING_CLARIFICATION,
            'output'      => $output,
            'finished_at' => null,
        ]);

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
    }

    /**
     * The current agent has asked another role to step in. Mark the
     * agent's TaskRun as awaiting_delegation, post a comment, and
     * reassign the ticket to the target role's tracker user. The
     * orchestrator will spawn the delegate's TaskRun the next time
     * the poller picks the (reassigned) ticket up.
     */
    private function pauseForDelegation(
        TaskRun $task,
        Run $run,
        string $output,
        Role $target,
        string $question,
        TrackerRegistry $trackers,
    ): void {
        $role = Role::from($task->role);
        $prefix = $role->commentPrefix();
        $body = "{$prefix} Delegating subtask {$task->task_id} ({$task->title}) to {$target->value}:\n\n{$question}";

        $task->update([
            'status'              => TaskRun::STATUS_AWAITING_DELEGATION,
            'delegated_to_role'   => $target->value,
            'delegation_question' => $question,
            'output'              => $output,
            'finished_at'         => null,
        ]);

        $run->update(['status' => Run::STATUS_PAUSED]);

        AgentMessage::create([
            'run_id'      => $run->id,
            'task_run_id' => $task->id,
            'author'      => 'system',
            'body'        => "Run paused: {$role->value} delegated to {$target->value}.\n\n{$question}",
        ]);

        $project = $run->project;
        if ($project === null) return;

        $tracker = $trackers->for($project);
        try {
            $tracker->addComment($run->issue_key, $body, $role);
            AiTeamLog::info("[ai-team] delegation requested by {$role->value} → {$target->value}", [
                'action'      => 'delegation.requested',
                'run_id'      => $run->id,
                'issue_key'   => $run->issue_key,
                'task_run_id' => $task->id,
                'role'        => $role->value,
                'to'          => $target->value,
                'question'    => mb_substr($question, 0, 500),
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to post delegation on {$run->issue_key}: {$e->getMessage()}",
                [
                    'action'      => 'comment.failed',
                    'run_id'      => $run->id,
                    'issue_key'   => $run->issue_key,
                    'task_run_id' => $task->id,
                    'role'        => $role->value,
                    'exception'   => $e::class,
                ]
            );
        }

        try {
            $tracker->assign($run->issue_key, $target, $role);
            AiTeamLog::info('[ai-team] delegation reassigned ticket', [
                'action'    => 'task.assigned',
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
                'role'      => $target->value,
                'from'      => $role->value,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to reassign {$run->issue_key} for delegation: {$e->getMessage()}", [
                'action'    => 'task.assign.failed',
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
                'role'      => $target->value,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Called when a delegate-mode TaskRun completes. Reassigns the Jira
     * ticket back to the delegator's role so the poller picks it up
     * and the orchestrator can resume the delegator with the delegate's
     * output now available in agent_messages.
     */
    private function returnToDelegator(TaskRun $delegate, Run $run, TrackerRegistry $trackers): void
    {
        $delegator = $delegate->delegatedFrom;
        if ($delegator === null) return;

        $delegatorRole = Role::tryFrom($delegator->role);
        if ($delegatorRole === null) return;

        $project = $run->project;
        if ($project === null) return;

        $tracker = $trackers->for($project);

        AgentMessage::create([
            'run_id'      => $run->id,
            'task_run_id' => $delegator->id,
            'author'      => 'system',
            'body'        => "Delegate {$delegate->role} finished — handing back to {$delegator->role}.",
        ]);

        try {
            $tracker->assign($run->issue_key, $delegatorRole, Role::from($delegate->role));
            AiTeamLog::info('[ai-team] delegate returning ticket to delegator', [
                'action'    => 'delegate.returned',
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
                'role'      => $delegator->role,
                'from'      => $delegate->role,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to return {$run->issue_key} to delegator: {$e->getMessage()}", [
                'action'    => 'task.assign.failed',
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
                'role'      => $delegator->role,
                'exception' => $e::class,
            ]);
        }
    }

    private function truncateOutput(string $output): string
    {
        $max = Settings::int('log_output_max', 4000);
        if ($max <= 0 || strlen($output) <= $max) {
            return $output;
        }
        return substr($output, 0, $max) . "\n…[truncated " . (strlen($output) - $max) . ' bytes]';
    }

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

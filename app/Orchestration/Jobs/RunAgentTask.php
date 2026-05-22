<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\Agents\AgentFactory;
use App\Agents\Outputs\OutputParser;
use App\Agents\Role;
use App\GitHub\BranchNamer;
use App\GitHub\WorktreeManager;
use App\Models\Agent as AgentModel;
use App\Models\AgentMessage;
use App\Models\Project;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\DependencyChecker;
use App\Orchestration\PromptComposer;
use App\Support\AiTeamLog;
use App\Support\Formatting\JiraCommentFormatter;
use App\Support\HttpErrorContext;
use App\Support\LiveAgentOutput;
use App\Support\ProjectResolver;
use App\Support\Settings;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;
use App\Telegram\TelegramNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class RunAgentTask implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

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
        WorktreeManager $worktrees,
        BranchNamer $branchNamer,
    ): void {
        /** @var TaskRun|null $task */
        $task = TaskRun::find($this->taskRunId);

        if ($task === null || $task->status !== TaskRun::STATUS_PENDING) {
            AiTeamLog::debug('[ai-team] worker skip (not pending)', [
                'task_run_id' => $this->taskRunId,
                'status' => $task?->status,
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
                'status' => TaskRun::STATUS_FAILED,
                'output' => 'Stopped by operator before starting.',
                'finished_at' => now(),
            ]);
            AiTeamLog::info('[ai-team] worker skipped — run stopped', [
                'action' => 'agent.stopped',
                'run_id' => $run->id,
                'task_run_id' => $task->id,
                'role' => $task->role,
            ]);

            $this->notifyTaskFailure($task, $run, 'Stopped by operator before starting.');

            return;
        }

        AiTeamLog::info('[ai-team] worker took task', [
            'action' => 'agent.took_task',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'task_run_id' => $task->id,
            'task_id' => $task->task_id,
            'role' => $task->role,
            'title' => $task->title,
        ]);

        $task->update([
            'status' => TaskRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        // A TaskRun is going active — the parent Run cannot legitimately stay
        // in PAUSED. Resume paths that dispatched this job (sibling wake-ups,
        // dependent dispatch, fresh spawn) don't always touch Run.status, so
        // flip it here to keep the dashboard/show page in sync with reality.
        if ($run->status === Run::STATUS_PAUSED) {
            $run->update(['status' => Run::STATUS_RUNNING]);
        }

        $this->claimTicket($run, Role::from($task->role), $trackers);

        try {
            $item = $this->reconstructTaskItem($run);
            $agentModel = $agents->resolveModel($project, $task->role);
            $agent = $agents->build($project, $agentModel);

            // Each TaskRun runs in a worktree scoped to ITS agent's project
            // path. When a Run has agents on different paths (multi-repo),
            // we end up with one worktree per path on the same branch — so
            // each agent's changes and PR target the correct repo. We fall
            // back to Run.working_dir when the agent has no path attached
            // (delegation-only roles), so PM-style runs still have a cwd.
            $workingDir = $this->resolveTaskWorkingDir(
                $task,
                $run,
                $project,
                $agentModel,
                $projects,
                $worktrees,
                $branchNamer,
            );

            AiTeamLog::info('[ai-team] worker executing agent', [
                'action' => 'agent.executing',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'task_run_id' => $task->id,
                'task_id' => $task->task_id,
                'role' => $task->role,
                'driver' => $agent->driverName(),
                'working_dir' => $workingDir,
            ]);

            // Reset any leftover live-output buffer from a prior run on
            // the same TaskRun (e.g. a parse-retry round trip).
            LiveAgentOutput::clear($task->id);

            $taskRunId = $task->id;
            $rawOutput = $agent->execute(
                userPrompt: $composer->forWorker($item, $run, $task, $workingDir),
                workingDirectory: $workingDir,
                onProcessStarted: function (int $pid) use ($task): void {
                    // Record the spawned CLI's PID so a Stop Run action
                    // can SIGTERM it. Best-effort — the row may have been
                    // updated/deleted in the meantime.
                    $task->forceFill(['cli_pid' => $pid])->saveQuietly();
                },
                onChunk: static function (string $chunk, string $stream) use ($taskRunId): void {
                    LiveAgentOutput::append($taskRunId, $chunk);
                },
            );

            // Live buffer is purely ephemeral — once the agent has
            // returned, the final output lives on the TaskRun row, so
            // drop the cache entry. Cleared again in the catch block
            // for failure paths.
            LiveAgentOutput::clear($task->id);

            AgentMessage::create([
                'run_id' => $run->id,
                'task_run_id' => $task->id,
                'author' => $task->role,
                'body' => $rawOutput,
            ]);

            $role = Role::from($task->role);

            try {
                $parsed = $parser->parse($role, $rawOutput);
            } catch (RuntimeException|InvalidArgumentException $parseError) {
                // Malformed JSON / wrong schema is the agent's mistake, not a
                // hard failure of the work. Re-engage the SAME agent with
                // feedback about what went wrong so it can resubmit valid
                // output. Only after a few retries do we give up and FAIL.
                $this->retryAfterParseFailure($task, $run, $rawOutput, $parseError);

                return;
            }

            if ($parsed->needsClarification) {
                $this->pauseForClarification($task, $run, $rawOutput, (string) $parsed->question, $trackers);

                return;
            }

            if ($parsed->needsDelegation && $parsed->delegationTarget !== null) {
                $this->pauseForDelegation($task, $run, $rawOutput, $parsed->delegationTarget, (string) $parsed->question, $trackers);

                return;
            }

            if ($parsed->needsWait && $parsed->waitOnTaskId !== null) {
                $this->pauseForSibling($task, $run, $rawOutput, $parsed->waitOnTaskId, (string) $parsed->question);

                return;
            }

            $renderedOutput = $parsed->toText();

            $task->update([
                'status' => TaskRun::STATUS_COMPLETED,
                'output' => $renderedOutput,
                'cli_pid' => null,
                'finished_at' => now(),
            ]);

            AiTeamLog::info('[ai-team] worker completed task', [
                'action' => 'agent.completed',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'task_run_id' => $task->id,
                'task_id' => $task->task_id,
                'role' => $task->role,
                'output_length' => strlen($renderedOutput),
                'output' => $this->truncateOutput($renderedOutput),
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
            LiveAgentOutput::clear($task->id);

            $task->update([
                'status' => TaskRun::STATUS_FAILED,
                'output' => '['.$e::class.'] '.$e->getMessage(),
                'cli_pid' => null,
                'finished_at' => now(),
            ]);

            AiTeamLog::error('[ai-team] worker failed task', [
                'action' => 'agent.failed',
                'run_id' => $task->run_id,
                'issue_key' => $task->run?->issue_key,
                'task_run_id' => $task->id,
                'task_id' => $task->task_id,
                'role' => $task->role,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            $this->notifyTaskFailure($task, $task->run, '['.$e::class.'] '.$e->getMessage());

            throw $e;
        }

        $this->maybeFinalise($task->run);
    }

    /**
     * Pick the cwd for this TaskRun. Order of preference:
     *
     *   1. The TaskRun's own previously-recorded working_dir (idempotent
     *      re-runs/parse retries land here unchanged).
     *   2. A worktree at <agent's project path>/.team/worktrees/<branch>,
     *      created on demand. Multiple TaskRuns sharing the same path
     *      reuse the same worktree (idempotent in WorktreeManager).
     *   3. Run.working_dir (the path the orchestrator picked at Run start
     *      for the assignee/PM/default).
     *   4. ProjectResolver fallback for the agent (raw project path with
     *      no worktree) — keeps legacy behaviour when neither path nor
     *      branch can be derived.
     *
     * The resolved value is persisted on the TaskRun so FinalizeRun and
     * the cleanup sweeps can find every worktree the run touched.
     */
    private function resolveTaskWorkingDir(
        TaskRun $task,
        Run $run,
        Project $project,
        AgentModel $agentModel,
        ProjectResolver $projects,
        WorktreeManager $worktrees,
        BranchNamer $branchNamer,
    ): ?string {
        if ((string) $task->working_dir !== '') {
            return (string) $task->working_dir;
        }

        $resolved = null;

        $projectPath = $projects->projectPathForAgent($project, $agentModel);
        if ($projectPath !== null) {
            $title = (string) ($run->issue_payload['title'] ?? '');
            $branch = $branchNamer->name($run->issue_key, $title);

            try {
                $resolved = $worktrees->create($projectPath, $branch);
            } catch (Throwable $e) {
                AiTeamLog::warning('[ai-team] worker worktree create failed, falling back', [
                    'action' => 'worktree.create.failed',
                    'run_id' => $run->id,
                    'task_run_id' => $task->id,
                    'role' => $task->role,
                    'project_path' => $projectPath->path,
                    'branch' => $branch,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
                $resolved = (string) $projectPath->path;
            }
        }

        if ($resolved === null && (string) $run->working_dir !== '') {
            $resolved = (string) $run->working_dir;
        }

        if ($resolved === null) {
            $resolved = $projects->resolveForAgent($project, $agentModel);
        }

        if ($resolved !== null && $resolved !== '') {
            $task->forceFill(['working_dir' => $resolved])->saveQuietly();
        }

        return $resolved;
    }

    private function dispatchReadyDependents(TaskRun $justFinished, DependencyChecker $deps): void
    {
        $candidates = TaskRun::where('run_id', $justFinished->run_id)
            ->where('id', '!=', $justFinished->id)
            ->where('status', TaskRun::STATUS_PENDING)
            ->get();

        foreach ($candidates as $dep) {
            $depList = $dep->depends_on ?? [];
            if (! in_array($justFinished->task_id, $depList, true)) {
                continue;
            }
            if (! $deps->isReady($dep)) {
                continue;
            }

            self::dispatch($dep->id);
        }

        // Wake any sibling that paused itself with WAITING_ON: <this task_id>.
        // These are dynamic runtime waits (not declared in the plan's
        // depends_on), so they live on a different status and need a separate
        // sweep here. Reset to PENDING so the worker re-runs from scratch with
        // the now-completed sibling's output visible in the team-status block
        // and (if listed) in upstream output.
        $awaiters = TaskRun::where('run_id', $justFinished->run_id)
            ->where('status', TaskRun::STATUS_AWAITING_SIBLING)
            ->where('wait_on_task_id', $justFinished->task_id)
            ->get();

        foreach ($awaiters as $awaiter) {
            $awaiter->update([
                'status' => TaskRun::STATUS_PENDING,
                'wait_on_task_id' => null,
                'started_at' => null,
            ]);

            AiTeamLog::info('[ai-team] sibling completed, waking awaiter', [
                'action' => 'awaiter.resumed',
                'run_id' => $awaiter->run_id,
                'task_run_id' => $awaiter->id,
                'task_id' => $awaiter->task_id,
                'role' => $awaiter->role,
                'completed_task_id' => $justFinished->task_id,
            ]);

            self::dispatch($awaiter->id);
        }
    }

    private function claimTicket(Run $run, Role $worker, TrackerRegistry $trackers): void
    {
        $project = $run->project;
        if ($project === null) {
            return;
        }

        try {
            $trackers->for($project)->assign($run->issue_key, $worker, $worker);
            AiTeamLog::info("[ai-team] ticket claimed by {$worker->value}", [
                'action' => 'task.assigned',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'role' => $worker->value,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to claim {$run->issue_key} as {$worker->value}: {$e->getMessage()}",
                [
                    'action' => 'task.assign.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'role' => $worker->value,
                    'exception' => $e::class,
                    ...HttpErrorContext::from($e),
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
        if ($project === null) {
            return;
        }

        // Raw agent output stays on TaskRun.output for internal review;
        // the Jira comment must not leak file paths, commit hashes, or
        // tool output, so we post a short first-person template instead.
        $body = JiraCommentFormatter::workerCompletion($role);

        try {
            $trackers->for($project)->addComment($run->issue_key, $body, $role);
            AiTeamLog::info("[ai-team] completion comment posted by {$role->value}", [
                'action' => 'comment.posted',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'task_run_id' => $task->id,
                'role' => $role->value,
                'preview' => mb_substr($body, 0, 200),
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to post completion comment on {$run->issue_key}: {$e->getMessage()}",
                [
                    'action' => 'comment.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'task_run_id' => $task->id,
                    'role' => $role->value,
                    'exception' => $e::class,
                    ...HttpErrorContext::from($e),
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
                'action' => 'run.finalising',
                'run_id' => $run->id,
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
        $body = JiraCommentFormatter::workerClarification($role, $question);

        try {
            $project = $run->project;
            if ($project !== null) {
                $trackers->for($project)->addComment($run->issue_key, $body, $role);
            }
            AiTeamLog::info("[ai-team] clarification requested by {$role->value}", [
                'action' => 'clarification.requested',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'task_run_id' => $task->id,
                'role' => $role->value,
                'question' => mb_substr($question, 0, 500),
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning(
                "[ai-team] failed to post clarification on {$run->issue_key}: {$e->getMessage()}",
                [
                    'action' => 'comment.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'task_run_id' => $task->id,
                    'role' => $role->value,
                    'exception' => $e::class,
                    ...HttpErrorContext::from($e),
                ]
            );
        }

        $task->update([
            'status' => TaskRun::STATUS_AWAITING_CLARIFICATION,
            'output' => $output,
            'finished_at' => null,
        ]);

        // Hold siblings while we wait for the human reply — but only ones
        // that are actually free to advance (PENDING/BLOCKED). Tasks already
        // paused for their own reason (AWAITING_SIBLING, AWAITING_DELEGATION)
        // have an independent resume condition; subordinating them to this
        // clarification would leave them stuck after the human replies,
        // because resume only restores AWAITING_CLARIFICATION rows.
        $run->tasks()
            ->where('id', '!=', $task->id)
            ->whereNotIn('status', [
                TaskRun::STATUS_COMPLETED,
                TaskRun::STATUS_FAILED,
                TaskRun::STATUS_RUNNING,
                TaskRun::STATUS_AWAITING_DELEGATION,
                TaskRun::STATUS_AWAITING_SIBLING,
            ])
            ->update(['status' => TaskRun::STATUS_AWAITING_CLARIFICATION]);

        $run->update(['status' => Run::STATUS_PAUSED]);

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $task->id,
            'author' => 'system',
            'body' => "Run paused: {$task->role} requested clarification.\n\n{$question}",
        ]);

        try {
            app(TelegramNotifier::class)->notifyRunPaused($run, $task->role, $question);
        } catch (Throwable $e) {
            AiTeamLog::warning('[ai-team] telegram notify failed for pause', [
                'action' => 'telegram.notify_paused.exception',
                'run_id' => $run->id,
                'task_run_id' => $task->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The current agent has asked another role to step in. Spawn the
     * delegate's TaskRun directly and dispatch it — no tracker round-trip,
     * no Run pause. The delegator goes into AWAITING_DELEGATION until the
     * delegate completes; returnToDelegator() then flips it back to PENDING
     * inline.
     *
     * If the requested target role has no enabled agent on this project,
     * fall back to the parse-retry pattern: re-engage the SAME agent with
     * the list of agents actually available on this project so it can
     * pick a real target (or complete the work itself).
     */
    private function pauseForDelegation(
        TaskRun $task,
        Run $run,
        string $output,
        Role $target,
        string $question,
        TrackerRegistry $trackers,
    ): void {
        $project = $run->project;

        if ($project === null || ! $this->projectHasEnabledAgentForRole($project, $target)) {
            $this->retryDelegationWithUnavailableTarget($task, $run, $output, $target, $project);

            return;
        }

        $role = Role::from($task->role);

        $delegate = TaskRun::create([
            'run_id' => $run->id,
            'task_id' => $target->value.'-d-'.Str::random(4),
            'role' => $target->value,
            'title' => 'Delegated from '.$role->value.': '.$task->title,
            'description' => $question,
            'depends_on' => [],
            'delegated_from_task_run_id' => $task->id,
        ]);

        $task->update([
            'status' => TaskRun::STATUS_AWAITING_DELEGATION,
            'delegated_to_role' => $target->value,
            'delegation_question' => $question,
            'output' => $output,
            'finished_at' => null,
        ]);

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $task->id,
            'author' => 'system',
            'body' => "{$role->value} delegated to {$target->value} (delegate task #{$delegate->id} dispatched).\n\n{$question}",
        ]);

        AiTeamLog::info("[ai-team] inline delegation dispatched by {$role->value} → {$target->value}", [
            'action' => 'delegation.dispatched',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'task_run_id' => $task->id,
            'delegate_task_run_id' => $delegate->id,
            'role' => $role->value,
            'to' => $target->value,
            'question' => mb_substr($question, 0, 500),
        ]);

        self::dispatch($delegate->id);
    }

    private function projectHasEnabledAgentForRole(Project $project, Role $role): bool
    {
        return $project->agents()
            ->where('role', $role->value)
            ->where('agents.enabled', true)
            ->exists();
    }

    /**
     * Delegation target had no enabled agent on this project. Re-engage
     * the same agent with the list of agents that ARE on this project so
     * it can pick a valid target (or change action to 'complete'). Mirrors
     * retryAfterParseFailure: PENDING + dispatch, capped by parse_retries.
     */
    private function retryDelegationWithUnavailableTarget(
        TaskRun $task,
        Run $run,
        string $rawOutput,
        Role $target,
        ?Project $project,
    ): void {
        $available = [];
        if ($project !== null) {
            $available = $project->agents()
                ->where('agents.enabled', true)
                ->pluck('role')
                ->unique()
                ->reject(static fn ($r) => $r === $task->role || $r === Role::ProjectManager->value)
                ->values()
                ->all();
        }

        $max = max(0, Settings::int('worker_parse_retries_max', 3));
        $retries = (int) ($task->parse_retries ?? 0) + 1;

        if ($retries > $max) {
            $task->update([
                'status' => TaskRun::STATUS_FAILED,
                'output' => "[delegation rejected after {$max} retries] target_role '{$target->value}' has no enabled agent on this project. Available: ".(implode(', ', $available) ?: '<none>')."\n\nLast raw output:\n".$rawOutput,
                'cli_pid' => null,
                'parse_retries' => $retries,
                'finished_at' => now(),
            ]);

            AiTeamLog::error('[ai-team] worker exhausted delegation retries', [
                'action' => 'delegation.exhausted',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'task_run_id' => $task->id,
                'role' => $task->role,
                'target' => $target->value,
                'available' => $available,
            ]);

            $this->notifyTaskFailure(
                $task,
                $run,
                "Delegation target '{$target->value}' unavailable after {$max} retries.",
            );

            return;
        }

        $list = $available === [] ? '<none — complete the work yourself>' : implode(', ', $available);
        $feedback = "Delegation rejected: target_role '{$target->value}' has no enabled agent on this project.\n\n"
            ."Available roles on this project: {$list}.\n\n"
            .'Either re-emit needs_delegation with target_role set to one of the available roles, '
            ."or change action to 'complete' and finish the work yourself.";

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $task->id,
            'author' => 'system',
            'body' => "[delegation_feedback] {$feedback}",
        ]);

        $task->update([
            'status' => TaskRun::STATUS_PENDING,
            'output' => $rawOutput,
            'cli_pid' => null,
            'parse_retries' => $retries,
            'started_at' => null,
            'finished_at' => null,
        ]);

        AiTeamLog::warning('[ai-team] delegation target unavailable, retrying', [
            'action' => 'delegation.retry',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'task_run_id' => $task->id,
            'role' => $task->role,
            'target' => $target->value,
            'available' => $available,
            'attempt' => $retries,
            'max' => $max,
        ]);

        self::dispatch($task->id);
    }

    /**
     * The agent's output didn't parse — malformed JSON, missing field, wrong
     * action. The work is probably fine; the formatting isn't. Re-engage the
     * SAME agent with a system message describing the parser error and the
     * raw output it produced, so it can resubmit valid JSON. Capped by
     * worker_parse_retries_max so a persistently broken agent can't loop
     * forever.
     */
    private function retryAfterParseFailure(
        TaskRun $task,
        Run $run,
        string $rawOutput,
        Throwable $parseError,
    ): void {
        $max = max(0, Settings::int('worker_parse_retries_max', 3));
        $retries = (int) ($task->parse_retries ?? 0) + 1;

        if ($retries > $max) {
            $task->update([
                'status' => TaskRun::STATUS_FAILED,
                'output' => "[parse failure after {$max} retries] ".$parseError->getMessage()
                                   ."\n\nLast raw output:\n".$rawOutput,
                'cli_pid' => null,
                'parse_retries' => $retries,
                'finished_at' => now(),
            ]);

            AiTeamLog::error('[ai-team] worker exhausted parse retries', [
                'action' => 'agent.parse_exhausted',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'task_run_id' => $task->id,
                'task_id' => $task->task_id,
                'role' => $task->role,
                'retries' => $retries,
                'message' => $parseError->getMessage(),
            ]);

            $this->notifyTaskFailure(
                $task,
                $run,
                'Parse retries exhausted: '.$parseError->getMessage(),
            );

            return;
        }

        $feedback = "Your previous response could not be parsed by the orchestrator and was rejected.\n\n"
            .'Parser error: '.$parseError->getMessage()."\n\n"
            .'Common causes: real newlines or unescaped quotes inside JSON string values, '
            ."trailing prose after the closing brace, missing required fields, wrong 'action'.\n\n"
            .'Re-emit your response as a SINGLE valid JSON object only. No markdown fences, no prose. '
            .'Pick one action from: complete | needs_clarification | needs_delegation | needs_wait. '
            .'Escape every embedded \\" and \\n inside string values.';

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $task->id,
            'author' => 'system',
            'body' => "[parse_feedback] {$feedback}",
        ]);

        $task->update([
            'status' => TaskRun::STATUS_PENDING,
            'output' => $rawOutput,
            'cli_pid' => null,
            'parse_retries' => $retries,
            'started_at' => null,
            'finished_at' => null,
        ]);

        AiTeamLog::warning('[ai-team] worker output failed to parse, retrying', [
            'action' => 'agent.parse_retry',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'task_run_id' => $task->id,
            'task_id' => $task->task_id,
            'role' => $task->role,
            'attempt' => $retries,
            'max' => $max,
            'message' => $parseError->getMessage(),
        ]);

        self::dispatch($task->id);
    }

    /**
     * Agent reported it is blocked on a sibling TaskRun in this run that
     * hasn't produced its output yet (e.g. frontend wants APIs that backend
     * is still building). No clarification, no delegation — just pause this
     * task until the named sibling reaches a terminal state. The wake-up is
     * driven by dispatchReadyDependents() when that sibling completes.
     *
     * Edge cases:
     *  - sibling already COMPLETED → resume immediately (the agent didn't
     *    realise output was already available; saves a round trip).
     *  - sibling FAILED → fail this task too; nothing useful to wait for.
     *  - sibling not in this run → fail with a clear message; the agent
     *    named something it shouldn't have.
     *  - sibling is the same task_id → fail; can't wait on yourself.
     */
    private function pauseForSibling(
        TaskRun $task,
        Run $run,
        string $output,
        string $waitOnTaskId,
        string $reason,
    ): void {
        if ($waitOnTaskId === $task->task_id) {
            $this->failWaitWithReason($task, $output, "Cannot wait on self ({$waitOnTaskId}).");

            return;
        }

        /** @var TaskRun|null $target */
        $target = $run->tasks()->where('task_id', $waitOnTaskId)->first();

        if ($target === null) {
            $this->failWaitWithReason(
                $task,
                $output,
                "wait_on_task_id '{$waitOnTaskId}' is not a sibling in this run.",
            );

            return;
        }

        if ($target->status === TaskRun::STATUS_COMPLETED) {
            $task->update([
                'status' => TaskRun::STATUS_PENDING,
                'wait_on_task_id' => null,
                'output' => $output,
                'started_at' => null,
            ]);

            AiTeamLog::info('[ai-team] wait target already completed, re-dispatching', [
                'action' => 'awaiter.short_circuit',
                'run_id' => $run->id,
                'task_run_id' => $task->id,
                'task_id' => $task->task_id,
                'wait_on' => $waitOnTaskId,
            ]);

            self::dispatch($task->id);

            return;
        }

        if ($target->status === TaskRun::STATUS_FAILED) {
            $this->failWaitWithReason(
                $task,
                $output,
                "Cannot proceed: sibling '{$waitOnTaskId}' has already FAILED.",
            );

            return;
        }

        $task->update([
            'status' => TaskRun::STATUS_AWAITING_SIBLING,
            'wait_on_task_id' => $waitOnTaskId,
            'output' => $output,
            'cli_pid' => null,
            'finished_at' => null,
        ]);

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $task->id,
            'author' => 'system',
            'body' => "{$task->role} paused, waiting on sibling {$waitOnTaskId}.\n\n{$reason}",
        ]);

        AiTeamLog::info('[ai-team] task paused, awaiting sibling', [
            'action' => 'awaiter.paused',
            'run_id' => $run->id,
            'task_run_id' => $task->id,
            'task_id' => $task->task_id,
            'role' => $task->role,
            'wait_on' => $waitOnTaskId,
            'reason' => mb_substr($reason, 0, 500),
        ]);
    }

    /**
     * Fan out a single TelegramNotifier::notifyRunFailed for a TaskRun that
     * has just flipped to STATUS_FAILED. Resolved via the service container
     * so we don't have to thread the dep through every failure site, and
     * wrapped in try/catch so a Telegram outage never re-fails a task that
     * already failed for its own reason.
     */
    private function notifyTaskFailure(TaskRun $task, ?Run $run, ?string $reason): void
    {
        if ($run === null) {
            return;
        }

        try {
            $prUrls = is_array($run->pr_urls) ? $run->pr_urls : [];
            app(TelegramNotifier::class)->notifyRunFailed($run, $task, $reason, $prUrls);
        } catch (Throwable $e) {
            AiTeamLog::warning('[ai-team] telegram notify failed for task failure', [
                'action' => 'telegram.notify_failed.exception',
                'run_id' => $run->id,
                'task_run_id' => $task->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function failWaitWithReason(TaskRun $task, string $rawOutput, string $reason): void
    {
        $task->update([
            'status' => TaskRun::STATUS_FAILED,
            'output' => $rawOutput."\n\n[wait rejected] ".$reason,
            'cli_pid' => null,
            'finished_at' => now(),
        ]);

        AiTeamLog::warning('[ai-team] wait rejected', [
            'action' => 'awaiter.rejected',
            'run_id' => $task->run_id,
            'task_run_id' => $task->id,
            'task_id' => $task->task_id,
            'role' => $task->role,
            'reason' => $reason,
        ]);

        $this->notifyTaskFailure($task, $task->run, $reason);
    }

    /**
     * Called when a delegate-mode TaskRun completes. Resumes the delegator
     * inline — flips it back to PENDING and dispatches it directly so the
     * dispatcher re-runs it with the delegate's output now visible in
     * agent_messages. No tracker reassignment: delegation is fully
     * orchestrated in-process.
     */
    private function returnToDelegator(TaskRun $delegate, Run $run, TrackerRegistry $trackers): void
    {
        $delegator = $delegate->delegatedFrom;
        if ($delegator === null) {
            return;
        }

        if (Role::tryFrom($delegator->role) === null) {
            return;
        }

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $delegator->id,
            'author' => 'system',
            'body' => "Delegate {$delegate->role} finished — resuming {$delegator->role}.",
        ]);

        $delegator->update([
            'status' => TaskRun::STATUS_PENDING,
            'delegated_to_role' => null,
            'delegation_question' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);

        AiTeamLog::info('[ai-team] delegate finished, resuming delegator inline', [
            'action' => 'delegator.resumed_inline',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'task_run_id' => $delegator->id,
            'delegate_task_run_id' => $delegate->id,
            'role' => $delegator->role,
            'from' => $delegate->role,
        ]);

        self::dispatch($delegator->id);
    }

    private function truncateOutput(string $output): string
    {
        $max = Settings::int('log_output_max', 4000);
        if ($max <= 0 || strlen($output) <= $max) {
            return $output;
        }

        return substr($output, 0, $max)."\n…[truncated ".(strlen($output) - $max).' bytes]';
    }

    private function reconstructTaskItem(Run $run): TaskItem
    {
        $payload = $run->issue_payload ?? [];
        // Older runs may have a payload missing 'id' — back-fill from
        // Run.issue_key so prompt composition still has a stable handle.
        if (! isset($payload['id']) || (string) $payload['id'] === '') {
            $payload['id'] = $run->issue_key;
        }

        return TaskItem::fromIssuePayload($payload);
    }
}

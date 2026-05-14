<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Agents\Roles\ProjectManagerAgent;
use App\GitHub\BranchNamer;
use App\GitHub\MergedWorktreeCleaner;
use App\GitHub\WorktreeManager;
use App\Models\Agent as AgentModel;
use App\Models\AgentMessage;
use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Orchestration\Jobs\RunAgentTask;
use App\Support\AiTeamLog;
use App\Support\HttpErrorContext;
use App\Support\ProjectResolver;
use App\Support\Settings;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;
use App\Telegram\TelegramNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class Orchestrator implements TaskOrchestrator
{
    public function __construct(
        private readonly AgentFactory $agents,
        private readonly ProjectResolver $projects,
        private readonly PromptComposer $prompts,
        private readonly TrackerRegistry $trackers,
        private readonly DependencyChecker $deps,
        private readonly WorktreeManager $worktrees,
        private readonly BranchNamer $branchNamer,
        private readonly MergedWorktreeCleaner $mergedWorktreeCleaner,
    ) {}

    public function startForTask(TaskItem $task, bool $returned, Project $project): Run
    {
        // Lazy GC: before we set up this run's worktree, prune any retained
        // worktrees from prior runs whose PRs have since been merged.
        try {
            $this->mergedWorktreeCleaner->sweep($project);
        } catch (Throwable $e) {
            AiTeamLog::warning('[ai-team] merged worktree sweep failed at run start', [
                'action' => 'worktree.merged.sweep.failed',
                'project' => $project->name,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }

        $assigneeAgent = $this->resolveAssigneeAgent($project, $task);
        $assigneeRole = $assigneeAgent !== null ? Role::tryFrom($assigneeAgent->role) : null;
        $isWorkerAssignee = $assigneeRole !== null
            && in_array($assigneeRole, Role::plannableRoles(), true);

        // Working dir is the worktree for this Run when the resolved agent
        // has a ProjectPath attached; otherwise null (PM/delegation-only
        // agents). All roles in a Run share the same worktree, so we lock
        // it in at Run-start and every later step reads Run.working_dir.
        $projectPath = $this->resolveProjectPathFor($project, $assigneeAgent, $assigneeRole);
        $workingDir = $projectPath !== null
            ? $this->ensureWorktree($projectPath, $task)
            : null;

        $activeRun = Run::where('issue_key', $task->id)
            ->where('project_id', $project->id)
            ->whereIn('status', [Run::STATUS_PAUSED, Run::STATUS_RUNNING])
            ->orderByDesc('id')
            ->first();

        AiTeamLog::info('[ai-team] task pickup', [
            'action' => 'task.pickup',
            'tracker' => $task->tracker,
            'issue_key' => $task->id,
            'project' => $project->name,
            'role' => $assigneeRole?->value,
            'returned' => $returned,
            'active_run_id' => $activeRun?->id,
            'active_status' => $activeRun?->status,
        ]);

        // Worker assignee — single-role flow (fresh, delegation pickup, or resume).
        if ($isWorkerAssignee) {
            if ($activeRun !== null) {
                return $this->handleWorkerOnActiveRun($activeRun, $assigneeRole, $task, $project, $workingDir);
            }

            return $this->startSingleRoleRun($task, $project, $assigneeRole, $workingDir);
        }

        // PM / service / unknown assignee — keep the legacy PM-plan flow.
        if ($activeRun !== null && $activeRun->status === Run::STATUS_PAUSED) {
            return $this->resumePmPausedRun($activeRun, $task, $project, $workingDir);
        }

        $sinceComments = $returned
            ? Run::where('issue_key', $task->id)
                ->where('project_id', $project->id)
                ->orderByDesc('created_at')
                ->first()?->created_at
            : null;

        return $this->startPmRun($task, $returned, $project, $workingDir, $sinceComments);
    }

    /**
     * Decide which agent should drive this ticket. Resolution order:
     *
     *   1. Explicit assignee-accountId match — if the ticket is assigned
     *      to a Jira user whose accountId matches one of this project's
     *      agents, that explicit assignment wins. Required for delegation
     *      to work: when an agent delegates, the ticket is reassigned to
     *      the delegate's account but the delegator's labels stay; if
     *      labels won, we'd loop the ticket back to the delegator forever.
     *   2. Label match — for unassigned (or shared service-account) tickets,
     *      the agent whose configured labels intersect the ticket's labels
     *      wins. This is the routing model where every agent shares one
     *      Jira user and skill is selected via a label like `backend`.
     *   3. null — no specific agent. Caller falls into the PM-plan flow,
     *      which is the documented default when no label is set.
     */
    private function resolveAssigneeAgent(Project $project, TaskItem $task): ?AgentModel
    {
        $config = $project->trackerConfig;

        $aid = trim($task->assigneeAccountId);
        if ($aid !== '' && $config !== null) {
            $byAssignee = $project->agents()
                ->whereHas('identities', function ($q) use ($config, $aid): void {
                    $q->where('tracker_config_id', $config->id)
                        ->where('account_id', $aid);
                })
                ->where('agents.enabled', true)
                ->first();

            if ($byAssignee instanceof AgentModel) {
                return $byAssignee;
            }
        }

        return $this->resolveAgentByLabels($project, $task);
    }

    /**
     * Return the first enabled project agent whose configured labels
     * intersect the ticket's labels (case-insensitive). Agents without
     * any configured labels never match — they're the implicit "no
     * label" pool that falls through to the PM flow.
     */
    private function resolveAgentByLabels(Project $project, TaskItem $task): ?AgentModel
    {
        if ($task->labels === []) {
            return null;
        }

        $ticketLabels = array_map('strtolower', $task->labels);

        $candidates = $project->agents()
            ->where('agents.enabled', true)
            ->whereNotNull('agents.labels')
            ->get()
            ->unique('id');

        foreach ($candidates as $agent) {
            $agentLabels = array_map('strtolower', (array) ($agent->labels ?? []));
            if ($agentLabels === []) {
                continue;
            }
            if (array_intersect($ticketLabels, $agentLabels) !== []) {
                return $agent;
            }
        }

        return null;
    }

    /**
     * Resolve the ProjectPath this Run will operate against. Mirrors the
     * legacy resolvePmWorkingDir() decision tree but returns the model
     * instead of the expanded string, so callers can hand it to the
     * WorktreeManager.
     *
     *  1. Worker assignee → that worker's attached path.
     *  2. PM flow → PM agent's attached path.
     *  3. Either case with no agent path → project default.
     *  4. None of the above → null (Run has no cwd).
     */
    private function resolveProjectPathFor(
        Project $project,
        ?AgentModel $assigneeAgent,
        ?Role $assigneeRole,
    ): ?ProjectPath {
        if ($assigneeAgent !== null) {
            $row = $this->projects->projectPathForAgent($project, $assigneeAgent);
            if ($row !== null) {
                return $row;
            }
        }

        // PM flow (or worker without an attached path): try the PM's path.
        try {
            $pmModel = $this->agents->resolveModel($project, Role::ProjectManager);
            $row = $this->projects->projectPathForAgent($project, $pmModel);
            if ($row !== null) {
                return $row;
            }
        } catch (Throwable) {
            // fall through to project-default
        }

        return $project->defaultPath();
    }

    /**
     * Create-or-reuse the per-Run worktree for this project path and
     * return its absolute path. Branch name comes from the canonical
     * BranchNamer, so the orchestrator and GitHubService agree on
     * what branch a Run lives on.
     *
     * Falls back to the raw project path if worktree creation fails —
     * an operator-only debugging environment shouldn't be worse off
     * than before this feature shipped.
     */
    private function ensureWorktree(ProjectPath $projectPath, TaskItem $task): string
    {
        $branch = $this->branchNamer->name($task->id, $task->title);

        try {
            return $this->worktrees->create($projectPath, $branch);
        } catch (Throwable $e) {
            AiTeamLog::warning('[ai-team] worktree create failed, falling back to project path', [
                'action' => 'worktree.create.failed',
                'project_path' => $projectPath->path,
                'branch' => $branch,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return (string) $projectPath->path;
        }
    }

    /**
     * Worker roles (backend/frontend/qa/security) that have an enabled agent
     * attached to this project. Passed to the PM so it only plans subtasks
     * for roles the orchestrator can actually dispatch.
     *
     * @return list<string>
     */
    private function availableWorkerRoles(Project $project): array
    {
        $available = [];
        foreach (Role::plannableRoles() as $r) {
            $exists = $project->agents()
                ->where('role', $r->value)
                ->where('agents.enabled', true)
                ->exists();
            if ($exists) {
                $available[] = $r->value;
            }
        }

        return $available;
    }

    // ---- Single-role (worker-assigned) flow ------------------------------

    private function startSingleRoleRun(TaskItem $task, Project $project, Role $role, ?string $workingDir): Run
    {
        $tracker = $this->trackers->for($project);
        $inProgress = Settings::string('status_in_progress', 'In Progress');

        $this->safeTransition($task->id, $tracker, $inProgress);
        $this->safeComment($task->id, $tracker,
            "ai-team picked up this task as {$role->value} and moved it to {$inProgress}.",
            $role,
        );

        $run = Run::create([
            'issue_key' => $task->id,
            'project_id' => $project->id,
            'working_dir' => $workingDir,
            'issue_payload' => $this->payloadFor($task),
            'status' => Run::STATUS_RUNNING,
        ]);

        $taskRun = TaskRun::create([
            'run_id' => $run->id,
            'task_id' => $role->value.'-1',
            'role' => $role->value,
            'title' => $task->title,
            'description' => $task->description,
            'depends_on' => [],
        ]);

        AgentMessage::create([
            'run_id' => $run->id,
            'author' => 'system',
            'body' => "Run started in single-role mode (assignee = {$role->value}).",
        ]);

        AiTeamLog::info('[ai-team] single-role run started', [
            'action' => 'run.started',
            'run_id' => $run->id,
            'issue_key' => $task->id,
            'role' => $role->value,
            'task_run_id' => $taskRun->id,
        ]);

        RunAgentTask::dispatch($taskRun->id);

        return $run->refresh();
    }

    private function handleWorkerOnActiveRun(Run $run, Role $assignee, TaskItem $task, Project $project, ?string $workingDir): Run
    {
        $this->refreshRunPayload($run, $task, $project, $workingDir);

        // Case 0: worker is resuming after clarification was requested.
        $awaitingClarification = $run->tasks()
            ->where('status', TaskRun::STATUS_AWAITING_CLARIFICATION)
            ->where('role', $assignee->value)
            ->get();

        if ($awaitingClarification->isNotEmpty()) {
            return $this->resumeWorkerAfterClarification($run, $awaitingClarification, $assignee, $task, $project);
        }

        // Case 1: incoming worker matches a delegation target on a paused TaskRun.
        $awaitingDelegate = $run->tasks()
            ->where('status', TaskRun::STATUS_AWAITING_DELEGATION)
            ->where('delegated_to_role', $assignee->value)
            ->orderByDesc('id')
            ->first();

        if ($awaitingDelegate !== null) {
            return $this->spawnDelegateTaskRun($run, $awaitingDelegate, $assignee, $task, $project);
        }

        // Case 2: incoming worker matches a TaskRun that was awaiting a delegate
        // who has now finished (delegate completed → reassigned ticket back).
        $delegatorAwaitingResume = $run->tasks()
            ->where('status', TaskRun::STATUS_AWAITING_DELEGATION)
            ->where('role', $assignee->value)
            ->whereExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('task_runs as delegate')
                    ->whereColumn('delegate.delegated_from_task_run_id', 'task_runs.id')
                    ->where('delegate.status', TaskRun::STATUS_COMPLETED);
            })
            ->orderByDesc('id')
            ->first();

        if ($delegatorAwaitingResume !== null) {
            return $this->resumeDelegator($run, $delegatorAwaitingResume, $task, $project);
        }

        // Case 3: incoming worker doesn't fit either branch on this run —
        // most likely a stale run from a prior assignment. Spawn a fresh
        // single-role TaskRun on the same Run (avoids creating ghost runs).
        AiTeamLog::warning('[ai-team] worker pickup did not match any awaiting state — spawning fresh subtask', [
            'action' => 'worker.spawn_fresh',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'role' => $assignee->value,
        ]);

        $existing = $run->tasks()->where('role', $assignee->value)
            ->whereIn('status', [TaskRun::STATUS_PENDING, TaskRun::STATUS_RUNNING, TaskRun::STATUS_AWAITING_DELEGATION])
            ->first();

        if ($existing !== null) {
            return $run; // already in flight
        }

        $tr = TaskRun::create([
            'run_id' => $run->id,
            'task_id' => $assignee->value.'-'.Str::random(4),
            'role' => $assignee->value,
            'title' => $task->title,
            'description' => $task->description,
            'depends_on' => [],
        ]);
        $run->update(['status' => Run::STATUS_RUNNING]);
        RunAgentTask::dispatch($tr->id);

        return $run->refresh();
    }

    private function spawnDelegateTaskRun(Run $run, TaskRun $delegator, Role $assignee, TaskItem $task, Project $project): Run
    {
        $tracker = $this->trackers->for($project);
        $inProgress = Settings::string('status_in_progress', 'In Progress');
        $this->safeTransition($task->id, $tracker, $inProgress);

        $delegate = TaskRun::create([
            'run_id' => $run->id,
            'task_id' => $assignee->value.'-d-'.Str::random(4),
            'role' => $assignee->value,
            'title' => 'Delegated from '.$delegator->role.': '.$task->title,
            'description' => (string) $delegator->delegation_question,
            'depends_on' => [],
            'delegated_from_task_run_id' => $delegator->id,
        ]);

        $run->update(['status' => Run::STATUS_RUNNING]);

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $delegate->id,
            'author' => 'system',
            'body' => "Delegate {$assignee->value} picked up work from {$delegator->role}: ".$delegator->delegation_question,
        ]);

        AiTeamLog::info('[ai-team] delegate spawned', [
            'action' => 'delegate.spawned',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'role' => $assignee->value,
            'delegator' => $delegator->role,
            'task_run_id' => $delegate->id,
        ]);

        RunAgentTask::dispatch($delegate->id);

        return $run->refresh();
    }

    private function resumeDelegator(Run $run, TaskRun $delegator, TaskItem $task, Project $project): Run
    {
        $tracker = $this->trackers->for($project);
        $inProgress = Settings::string('status_in_progress', 'In Progress');
        $this->safeTransition($task->id, $tracker, $inProgress);

        $delegator->update([
            'status' => TaskRun::STATUS_PENDING,
            'delegated_to_role' => null,
            'delegation_question' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);
        $run->update(['status' => Run::STATUS_RUNNING]);

        AgentMessage::create([
            'run_id' => $run->id,
            'task_run_id' => $delegator->id,
            'author' => 'system',
            'body' => "Resuming {$delegator->role} after delegate response.",
        ]);

        AiTeamLog::info('[ai-team] delegator resuming after delegate response', [
            'action' => 'delegator.resumed',
            'run_id' => $run->id,
            'task_run_id' => $delegator->id,
            'role' => $delegator->role,
        ]);

        RunAgentTask::dispatch($delegator->id);

        return $run->refresh();
    }

    private function resumeWorkerAfterClarification(Run $run, $awaiting, Role $assignee, TaskItem $task, Project $project): Run
    {
        $tracker = $this->trackers->for($project);
        $inProgress = Settings::string('status_in_progress', 'In Progress');

        $this->safeTransition($task->id, $tracker, $inProgress);
        $this->safeComment($task->id, $tracker,
            "ai-team resuming this task as {$assignee->value} after clarification — moved to {$inProgress}.",
            $assignee,
        );

        // The resuming worker's tasks always go back to PENDING — that's the
        // role the human replied to.
        foreach ($awaiting as $taskRun) {
            $taskRun->update([
                'status' => TaskRun::STATUS_PENDING,
                'started_at' => null,
                'finished_at' => null,
            ]);
        }

        // Sibling tasks of OTHER roles that got swept into AWAITING_CLARIFICATION
        // by pauseForClarification also need to be released, otherwise the
        // dispatch loop (which only picks up PENDING) leaves them stuck.
        // If a swept task still has wait_on_task_id / delegated_to_role set,
        // restore that paused-for-its-own-reason state instead of PENDING.
        $otherSwept = $run->tasks()
            ->where('status', TaskRun::STATUS_AWAITING_CLARIFICATION)
            ->where('role', '!=', $assignee->value)
            ->get();

        foreach ($otherSwept as $sibling) {
            if (! empty($sibling->wait_on_task_id)) {
                $sibling->update(['status' => TaskRun::STATUS_AWAITING_SIBLING]);

                continue;
            }
            if (! empty($sibling->delegated_to_role)) {
                $sibling->update(['status' => TaskRun::STATUS_AWAITING_DELEGATION]);

                continue;
            }
            $sibling->update([
                'status' => TaskRun::STATUS_PENDING,
                'started_at' => null,
                'finished_at' => null,
            ]);
        }

        $run->update(['status' => Run::STATUS_RUNNING]);

        foreach ($awaiting->fresh() as $taskRun) {
            if (! $this->deps->isReady($taskRun)) {
                continue;
            }
            RunAgentTask::dispatch($taskRun->id);
        }

        // Also dispatch any other-role siblings we just released to PENDING
        // whose deps are satisfied — they could be ready to run independently
        // of the role that replied.
        foreach ($otherSwept->fresh()->where('status', TaskRun::STATUS_PENDING) as $sibling) {
            if (! $this->deps->isReady($sibling)) {
                continue;
            }
            RunAgentTask::dispatch($sibling->id);
        }

        AgentMessage::create([
            'run_id' => $run->id,
            'author' => 'system',
            'body' => "Resuming {$assignee->value} after clarification.",
        ]);

        AiTeamLog::info('[ai-team] worker resuming after clarification', [
            'action' => 'worker.resumed',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'role' => $assignee->value,
        ]);

        return $run->refresh();
    }

    // ---- PM-plan flow (legacy, used when assignee is service/PM) ---------

    private function startPmRun(TaskItem $task, bool $returned, Project $project, ?string $workingDir, $sinceComments): Run
    {
        $tracker = $this->trackers->for($project);
        $inProgress = Settings::string('status_in_progress', 'In Progress');

        $this->safeTransition($task->id, $tracker, $inProgress);
        $this->safeComment($task->id, $tracker,
            "ai-team picked up this task and moved it to {$inProgress}.",
            Role::ProjectManager,
        );
        try {
            $tracker->assign($task->id, Role::ProjectManager, Role::ProjectManager);
            AiTeamLog::info('[ai-team] task assigned to pm', [
                'action' => 'task.assigned',
                'issue_key' => $task->id,
                'role' => Role::ProjectManager->value,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to assign {$task->id} to pm: {$e->getMessage()}", [
                'action' => 'task.assign.failed',
                'issue_key' => $task->id,
                'role' => Role::ProjectManager->value,
                'exception' => $e::class,
                ...HttpErrorContext::from($e),
            ]);
        }

        $run = Run::create([
            'issue_key' => $task->id,
            'project_id' => $project->id,
            'working_dir' => $workingDir,
            'issue_payload' => $this->payloadFor($task),
            'status' => Run::STATUS_RUNNING,
        ]);

        return $this->planAndDispatch($run, $task, $project, $workingDir, $returned, $sinceComments);
    }

    private function resumePmPausedRun(Run $run, TaskItem $task, Project $project, ?string $workingDir): Run
    {
        $this->refreshRunPayload($run, $task, $project, $workingDir);

        $tracker = $this->trackers->for($project);
        $inProgress = Settings::string('status_in_progress', 'In Progress');
        $this->safeTransition($task->id, $tracker, $inProgress);
        $this->safeComment($task->id, $tracker,
            "ai-team resuming this task after clarification — moved to {$inProgress}.",
            Role::ProjectManager,
        );

        if ($run->tasks()->count() === 0) {
            return $this->planAndDispatch($run, $task, $project, $workingDir, returned: true, sinceComments: null);
        }

        $awaiting = $run->tasks()
            ->where('status', TaskRun::STATUS_AWAITING_CLARIFICATION)
            ->get();

        foreach ($awaiting as $taskRun) {
            $taskRun->update([
                'status' => TaskRun::STATUS_PENDING,
                'started_at' => null,
                'finished_at' => null,
            ]);
        }

        // Set RUNNING before dispatch — in sync queue mode the dispatched job
        // executes inline and may transition the Run itself (e.g. clarification
        // → PAUSED). Updating after the loop would overwrite that legitimate
        // state with RUNNING.
        $run->update(['status' => Run::STATUS_RUNNING]);

        foreach ($awaiting->fresh() as $taskRun) {
            if (! $this->deps->isReady($taskRun)) {
                continue;
            }
            RunAgentTask::dispatch($taskRun->id);
        }

        return $run->refresh();
    }

    private function pausePmForClarification(Run $run, TaskItem $task, Project $project, string $question): Run
    {
        $tracker = $this->trackers->for($project);
        $body = "[PM] Clarification requested before planning {$task->id}:\n\n{$question}\n\n"
              .'Reply on this task and move it back to To Do to resume.';

        try {
            $tracker->addComment($task->id, $body, Role::ProjectManager);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to post PM clarification on {$task->id}: {$e->getMessage()}", [
                'run_id' => $run->id,
                'exception' => $e::class,
                ...HttpErrorContext::from($e),
            ]);
        }

        $run->update(['status' => Run::STATUS_PAUSED]);

        AgentMessage::create([
            'run_id' => $run->id,
            'author' => 'pm',
            'body' => "Run paused: PM requested clarification.\n\n{$question}",
        ]);

        try {
            app(TelegramNotifier::class)->notifyRunPaused($run, 'pm', $question);
        } catch (Throwable $e) {
            AiTeamLog::warning('[ai-team] telegram notify failed for PM pause', [
                'action' => 'telegram.notify_paused.exception',
                'run_id' => $run->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }

        return $run->refresh();
    }

    private function planAndDispatch(Run $run, TaskItem $task, Project $project, ?string $workingDir, bool $returned, $sinceComments): Run
    {
        $pm = $this->agents->make($project, Role::ProjectManager);
        if (! $pm instanceof ProjectManagerAgent) {
            throw new RuntimeException('Configured pm agent must extend ProjectManagerAgent (set class_override on the agent row).');
        }

        AiTeamLog::info('[ai-team] PM planning', [
            'action' => 'pm.planning',
            'run_id' => $run->id,
            'issue_key' => $task->id,
            'role' => Role::ProjectManager->value,
            'driver' => $pm->driverName(),
        ]);

        $planResult = $pm->plan(
            $this->prompts->forProjectManager(
                $task,
                $returned,
                $sinceComments,
                $this->availableWorkerRoles($project),
            ),
            $workingDir,
        );

        if ($planResult->needsClarification) {
            return $this->pausePmForClarification($run, $task, $project, $planResult->question ?? '');
        }

        $items = $planResult->plan;

        $planSummary = array_map(
            static fn ($item): array => [
                'id' => $item->id,
                'role' => $item->role->value,
                'title' => $item->title,
                'depends_on' => $item->dependsOn,
            ],
            $items,
        );

        $headline = implode(', ', array_map(
            static fn (array $i): string => "{$i['id']} [{$i['role']}] {$i['title']}",
            $planSummary,
        ));

        AiTeamLog::info("[ai-team] PM produced plan ({$headline})", [
            'action' => 'pm.plan_produced',
            'run_id' => $run->id,
            'issue_key' => $task->id,
            'role' => Role::ProjectManager->value,
            'task_count' => count($items),
            'plan' => $planSummary,
        ]);

        DB::transaction(function () use ($run, $items): void {
            $run->update(['plan' => array_map(static fn ($i) => $i->toArray(), $items)]);
            foreach ($items as $item) {
                TaskRun::create([
                    'run_id' => $run->id,
                    'task_id' => $item->id,
                    'role' => $item->role,
                    'title' => $item->title,
                    'description' => $item->description,
                    'depends_on' => $item->dependsOn,
                ]);
            }
            AgentMessage::create([
                'run_id' => $run->id,
                'author' => 'pm',
                'body' => 'Plan: '.json_encode($run->plan, JSON_PRETTY_PRINT),
            ]);
        });

        foreach ($run->tasks()->get() as $taskRun) {
            if ($this->deps->isReady($taskRun)) {
                RunAgentTask::dispatch($taskRun->id);
            }
        }

        return $run->refresh();
    }

    public function abortRunForExternalDone(Run $run, Project $project): void
    {
        if ($run->status === Run::STATUS_COMPLETED) {
            return;
        }

        $tracker = $this->trackers->for($project);

        // Strip agent-routing labels so a re-opened ticket doesn't
        // immediately re-enter the queue on the same labels.
        $labels = [];
        foreach ($project->agents()->get()->unique('id') as $agent) {
            foreach ((array) ($agent->labels ?? []) as $lbl) {
                if (is_string($lbl) && trim($lbl) !== '') {
                    $labels[] = trim($lbl);
                }
            }
        }
        $labels = array_values(array_unique($labels));

        if ($labels !== []) {
            try {
                $tracker->removeLabels($run->issue_key, $labels);
                AiTeamLog::info('[ai-team] external-done: agent labels stripped', [
                    'action' => 'task.labels.stripped',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'labels' => $labels,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] external-done: failed to strip labels on {$run->issue_key}: {$e->getMessage()}", [
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'exception' => $e::class,
                ]);
            }
        }

        try {
            $tracker->unassign($run->issue_key);
            AiTeamLog::info("[ai-team] external-done: ticket {$run->issue_key} unassigned", [
                'action' => 'task.unassigned',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] external-done: failed to unassign {$run->issue_key}: {$e->getMessage()}", [
                'action' => 'task.unassign.failed',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'exception' => $e::class,
            ]);
        }

        $run->update([
            'status' => Run::STATUS_COMPLETED,
            'summary' => trim((string) $run->summary) !== ''
                ? $run->summary
                : 'Run aborted: ticket was moved to Done outside ai-team while paused.',
        ]);

        AgentMessage::create([
            'run_id' => $run->id,
            'author' => 'system',
            'body' => 'Run aborted: ticket moved to a Done status outside ai-team. Agent labels stripped and assignee cleared.',
        ]);

        AiTeamLog::info('[ai-team] external-done: run marked completed', [
            'action' => 'run.aborted_external_done',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
        ]);
    }

    // ---- Shared helpers --------------------------------------------------

    private function refreshRunPayload(Run $run, TaskItem $task, Project $project, ?string $workingDir): void
    {
        $payload = $run->issue_payload ?? [];
        $payload['comments'] = array_map(
            static fn ($c): array => [
                'author' => $c->author,
                'createdAt' => $c->createdAt,
                'body' => $c->body,
            ],
            $task->comments,
        );

        // Never overwrite an existing working_dir on resume: it already
        // points at the Run's per-worktree checkout. Falling back to the
        // caller's $workingDir would replace that with the agent's raw
        // project path and trample the worktree contract.
        $update = [
            'issue_payload' => $payload,
            'project_id' => $project->id,
        ];
        if ((string) $run->working_dir === '' && $workingDir !== null) {
            $update['working_dir'] = $workingDir;
        }

        $run->update($update);
    }

    private function safeTransition(string $taskId, $tracker, string $status): void
    {
        try {
            $tracker->transition($taskId, $status);
            AiTeamLog::info("[ai-team] task transitioned to {$status}", [
                'action' => 'task.transitioned',
                'issue_key' => $taskId,
                'to_status' => $status,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to transition {$taskId} to {$status}: {$e->getMessage()}", [
                'action' => 'task.transition.failed',
                'issue_key' => $taskId,
                'to_status' => $status,
                'exception' => $e::class,
                ...HttpErrorContext::from($e),
            ]);
        }
    }

    private function safeComment(string $taskId, $tracker, string $body, Role $author): void
    {
        try {
            $tracker->addComment($taskId, $body, $author);
            AiTeamLog::info("[ai-team] comment posted by {$author->value}", [
                'action' => 'comment.posted',
                'issue_key' => $taskId,
                'role' => $author->value,
                'preview' => mb_substr($body, 0, 200),
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to post comment on {$taskId}: {$e->getMessage()}", [
                'action' => 'comment.failed',
                'issue_key' => $taskId,
                'role' => $author->value,
                'exception' => $e::class,
                ...HttpErrorContext::from($e),
            ]);
        }
    }

    private function payloadFor(TaskItem $task): array
    {
        return [
            'id' => $task->id,
            'projectId' => $task->projectId,
            'title' => $task->title,
            'description' => $task->description,
            'type' => $task->type,
            'priority' => $task->priority,
            'assignee' => $task->assignee,
            // assigneeAccountId + labels drive resolveAssigneeAgent, so they
            // must be on the payload for a Restart to land on the right
            // worker (otherwise restart silently falls through to PM-flow).
            'assigneeAccountId' => $task->assigneeAccountId,
            'labels' => $task->labels,
            'tracker' => $task->tracker,
            'comments' => array_map(
                static fn ($c): array => [
                    'author' => $c->author,
                    'createdAt' => $c->createdAt,
                    'body' => $c->body,
                ],
                $task->comments,
            ),
        ];
    }
}

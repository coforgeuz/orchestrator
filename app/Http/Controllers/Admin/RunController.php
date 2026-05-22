<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Agents\Role;
use App\Http\Controllers\Controller;
use App\Models\AgentLog;
use App\Models\Project;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Support\AiTeamLog;
use App\Support\Formatting\ActivityLogFormatter;
use App\Support\LiveAgentOutput;
use App\Tasks\TaskItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

final class RunController extends Controller
{
    public function logsStream(Request $request, Run $run): JsonResponse
    {
        $sinceId = (int) $request->query('since_id', 0);
        $limit = max(1, min(100, (int) $request->query('limit', 40)));

        $query = AgentLog::query()
            ->forRun($run->id)
            ->forRole($request->query('role') ?: null)
            ->forLevel($request->query('level') ?: null)
            ->forAction($request->query('action') ?: null);

        if ($taskRunId = (int) $request->query('task_run_id')) {
            // Keep run-level infrastructure logs visible alongside the
            // selected subtask's logs, so the narrative (pickup → planning
            // → assigned) isn't broken when filtering by subtask.
            $query->where(function ($q) use ($taskRunId): void {
                $q->where('task_run_id', $taskRunId)->orWhereNull('task_run_id');
            });
        }

        if ($sinceId > 0) {
            $query->where('id', '>', $sinceId);
        }

        $logs = $query->orderBy('id', $sinceId > 0 ? 'asc' : 'desc')
            ->limit($limit)
            ->get();

        $run->refresh();
        $run->load(['tasks' => fn ($q) => $q->orderBy('id')]);

        $previousActions = $this->previousActionsForRunLogs($run->id, $logs);

        return response()->json([
            'logs' => $logs->map(fn (AgentLog $log) => [
                'id' => $log->id,
                'created_at' => $log->created_at?->toIso8601String(),
                'created_at_human' => $log->created_at?->toDateTimeString(),
                'level' => $log->level,
                'agent_role' => $log->agent_role,
                'action' => $log->action,
                'message' => $this->humanLogMessage($log, $previousActions[$log->id] ?? null),
                'context' => $log->context,
            ])->values(),
            'max_id' => (int) (AgentLog::query()->forRun($run->id)->max('id') ?? 0),
            'run' => [
                'status' => $run->status,
                'pr_url' => $run->pr_url,
                'updated_at' => $run->updated_at?->toIso8601String(),
                'summary' => $run->summary,
            ],
            'tasks' => $run->tasks->map(fn ($tr) => [
                'id' => $tr->id,
                'task_id' => $tr->task_id,
                'role' => $tr->role,
                'title' => $tr->title,
                'status' => $tr->status,
                'started_at' => $tr->started_at?->toIso8601String(),
                'finished_at' => $tr->finished_at?->toIso8601String(),
                'logs_url' => route('admin.runs.show', ['run' => $run, 'task_run_id' => $tr->id]).'#logs',
                'live_output_url' => route('admin.runs.tasks.live-output', ['run' => $run, 'taskRun' => $tr->id]),
            ])->values(),
        ]);
    }

    /**
     * Realtime stdout/stderr buffer for an in-flight agent CLI process.
     * Returns the current accumulated output and whether the TaskRun is
     * still running, so the UI can stop polling when execution ends.
     * The buffer is intentionally ephemeral: cleared by the worker on
     * completion and never persisted to the DB.
     */
    public function liveOutput(Run $run, TaskRun $taskRun): JsonResponse
    {
        if ($taskRun->run_id !== $run->id) {
            abort(404);
        }

        $buffer = LiveAgentOutput::get($taskRun->id);
        $running = $taskRun->status === TaskRun::STATUS_RUNNING;

        // JSON_INVALID_UTF8_SUBSTITUTE belt-and-suspenders: get() already
        // sanitises the buffer, but an invalid byte slipping in elsewhere
        // shouldn't 500 the polling endpoint.
        return response()->json([
            'task_run_id' => $taskRun->id,
            'status' => $taskRun->status,
            'running' => $running,
            'output' => $buffer ?? '',
            'has_buffer' => $buffer !== null,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function index(Request $request): View
    {
        $query = Run::query()->with('project')->latest('id');

        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }

        if ($projectId = (int) $request->query('project_id')) {
            $query->where('project_id', $projectId);
        }

        if ($needle = trim((string) $request->query('q', ''))) {
            $query->where('issue_key', 'like', "%{$needle}%");
        }

        $runs = $query->paginate(20)->withQueryString();

        return view('admin.runs.index', [
            'runs' => $runs,
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'statuses' => [
                Run::STATUS_PENDING,
                Run::STATUS_RUNNING,
                Run::STATUS_PAUSED,
                Run::STATUS_COMPLETED,
                Run::STATUS_FAILED,
            ],
            'filters' => [
                'status' => $status ?? '',
                'project_id' => $request->query('project_id', ''),
                'q' => $needle ?? '',
            ],
        ]);
    }

    public function show(Request $request, Run $run): View
    {
        $run->load(['project', 'tasks' => fn ($q) => $q->orderBy('id')]);
        $workingDirs = $this->workingDirsForRun($run);
        $prLinks = $this->prLinksForRun($run);

        $logsQuery = AgentLog::query()
            ->forRun($run->id)
            ->forRole($request->query('role') ?: null)
            ->forLevel($request->query('level') ?: null)
            ->forAction($request->query('action') ?: null)
            ->latest('id');

        if ($taskRunId = (int) $request->query('task_run_id')) {
            $logsQuery->where(function ($q) use ($taskRunId): void {
                $q->where('task_run_id', $taskRunId)->orWhereNull('task_run_id');
            });
        }

        $logs = $logsQuery->paginate(25, ['*'], 'logs')->withQueryString();

        $previousActions = $this->previousActionsForRunLogs($run->id, $logs->getCollection());
        foreach ($logs->getCollection() as $log) {
            $log->setAttribute('message', $this->humanLogMessage($log, $previousActions[$log->id] ?? null));
        }

        $availableActions = AgentLog::query()
            ->forRun($run->id)
            ->whereNotNull('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        return view('admin.runs.show', [
            'run' => $run,
            'logs' => $logs,
            'roles' => Role::cases(),
            'availableActions' => $availableActions,
            'workingDirs' => $workingDirs,
            'prLinks' => $prLinks,
            'filters' => [
                'role' => (string) $request->query('role', ''),
                'level' => (string) $request->query('level', ''),
                'action' => (string) $request->query('action', ''),
                'task_run_id' => (string) $request->query('task_run_id', ''),
            ],
        ]);
    }

    public function stop(Run $run): RedirectResponse
    {
        if (in_array($run->status, [Run::STATUS_COMPLETED, Run::STATUS_FAILED, Run::STATUS_STOPPED], true)) {
            return back()->with('status', "Run {$run->issue_key} is already finished — nothing to stop.");
        }

        DB::transaction(function () use ($run): void {
            $run->update([
                'status' => Run::STATUS_STOPPED,
                'stop_requested_at' => now(),
                'summary' => trim((string) $run->summary) !== ''
                    ? $run->summary
                    : 'Stopped by operator.',
            ]);

            $run->tasks()
                ->whereNotIn('status', [
                    TaskRun::STATUS_COMPLETED,
                    TaskRun::STATUS_FAILED,
                ])
                ->update([
                    'status' => TaskRun::STATUS_FAILED,
                    'finished_at' => now(),
                ]);
        });

        $killed = $this->killRunningCliProcesses($run);

        AiTeamLog::warning("[ai-team] run {$run->issue_key} stopped by operator", [
            'action' => 'run.stopped',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'killed_pids' => $killed,
        ]);

        $msg = "Run {$run->issue_key} stopped.";
        if ($killed !== []) {
            $msg .= ' Killed PIDs: '.implode(', ', $killed).'.';
        }

        return back()->with('status', $msg);
    }

    /**
     * Re-run a finished Run from scratch. The original Run row is left
     * untouched as audit; restart creates a brand-new Run via the same
     * entrypoint the poller uses (Orchestrator::startForTask), seeded from
     * the original's stored issue_payload. The resolved assignee/role can
     * differ from the prior attempt if the project's agent labels or
     * tracker assignment have since changed — that's intentional.
     */
    public function restart(Run $run, TaskOrchestrator $orchestrator): RedirectResponse
    {
        $terminal = [Run::STATUS_COMPLETED, Run::STATUS_FAILED, Run::STATUS_STOPPED];
        if (! in_array($run->status, $terminal, true)) {
            return back()->with('error',
                "Run {$run->issue_key} is {$run->status} — stop it before restarting.");
        }

        $project = $run->project;
        if ($project === null) {
            return back()->with('error',
                "Run {$run->issue_key} has no project — cannot restart.");
        }

        $payload = $run->issue_payload ?? [];
        if (! isset($payload['id']) || (string) $payload['id'] === '') {
            $payload['id'] = $run->issue_key;
        }

        try {
            $task = TaskItem::fromIssuePayload($payload);
            $newRun = $orchestrator->startForTask($task, returned: false, project: $project);
        } catch (Throwable $e) {
            AiTeamLog::error("[ai-team] run {$run->issue_key} restart failed: {$e->getMessage()}", [
                'action' => 'run.restart.failed',
                'previous_run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'exception' => $e::class,
            ]);

            return back()->with('error', "Restart failed: {$e->getMessage()}");
        }

        AiTeamLog::info("[ai-team] run {$run->issue_key} restarted by operator", [
            'action' => 'run.restarted',
            'previous_run_id' => $run->id,
            'new_run_id' => $newRun->id,
            'issue_key' => $newRun->issue_key,
        ]);

        return redirect()
            ->route('admin.runs.show', $newRun)
            ->with('status', "Restarted {$run->issue_key} as new run #{$newRun->id} (run #{$run->id} preserved).");
    }

    /**
     * Best-effort: SIGTERM every recorded CLI PID for this run's tasks.
     * Returns the PIDs we actually signalled.
     *
     * @return list<int>
     */
    private function killRunningCliProcesses(Run $run): array
    {
        if (! function_exists('posix_kill')) {
            return [];
        }

        $pids = $run->tasks()
            ->whereNotNull('cli_pid')
            ->pluck('cli_pid')
            ->filter()
            ->map(fn ($p) => (int) $p)
            ->values()
            ->all();

        $signalled = [];
        foreach ($pids as $pid) {
            if ($pid <= 0) {
                continue;
            }
            if (@posix_kill($pid, 15)) { // SIGTERM
                $signalled[] = $pid;
            }
        }

        if ($signalled !== []) {
            $run->tasks()
                ->whereIn('cli_pid', $signalled)
                ->update(['cli_pid' => null]);
        }

        return $signalled;
    }

    /**
     * Distinct cwds the run actually operated in, grouped by role. Sourced
     * from each TaskRun.working_dir (the truth post "worktree per agent"),
     * with labels resolved by longest-prefix match against the project's
     * configured project_paths. Falls back to Run.working_dir under a
     * generic 'run' bucket only when no TaskRun has captured a cwd yet
     * (very early in a run, or PM-only runs with no per-role worktree).
     *
     * @return array<string, list<array{path: string, label: ?string}>>
     */
    private function workingDirsForRun(Run $run): array
    {
        $grouped = [];
        $projectPaths = $this->projectPathsFor($run);

        foreach ($run->tasks as $tr) {
            $wd = (string) $tr->working_dir;
            $role = (string) $tr->role;
            if ($wd === '' || $role === '') {
                continue;
            }
            $grouped[$role] ??= [];
            foreach ($grouped[$role] as $existing) {
                if ($existing['path'] === $wd) {
                    continue 2;
                }
            }
            $grouped[$role][] = ['path' => $wd, 'label' => $this->labelForPath($wd, $projectPaths)];
        }

        if ($grouped === [] && (string) $run->working_dir !== '') {
            $grouped['run'][] = [
                'path' => (string) $run->working_dir,
                'label' => $this->labelForPath((string) $run->working_dir, $projectPaths),
            ];
        }

        return $grouped;
    }

    /**
     * Flatten the run's stored PR URLs into a render-ready list. `pr_urls`
     * is `array<string,string>` keyed by working_dir (one entry per repo
     * the run touched, populated by FinalizeRun); the legacy `pr_url`
     * column is only used as a fallback for older runs that predate the
     * multi-repo column. Each link gets a friendly label resolved from
     * the working_dir's project_path so operators can tell repos apart.
     *
     * @return list<array{url: string, label: string}>
     */
    private function prLinksForRun(Run $run): array
    {
        $prUrls = $run->pr_urls;

        if (is_array($prUrls) && $prUrls !== []) {
            $projectPaths = $this->projectPathsFor($run);
            $links = [];
            foreach ($prUrls as $workingDir => $url) {
                if (! is_string($url) || $url === '') {
                    continue;
                }
                $links[] = [
                    'url' => $url,
                    'label' => $this->labelForPath((string) $workingDir, $projectPaths)
                        ?? $this->fallbackLabelForPath((string) $workingDir),
                ];
            }

            return $links;
        }

        if ((string) $run->pr_url !== '') {
            return [['url' => (string) $run->pr_url, 'label' => 'PR']];
        }

        return [];
    }

    /**
     * Configured project_paths for this run's project, sorted longest-first
     * for unambiguous prefix matching against a working dir.
     *
     * @return list<array{path: string, label: ?string}>
     */
    private function projectPathsFor(Run $run): array
    {
        if ($run->project === null) {
            return [];
        }

        return DB::table('project_paths')
            ->where('project_id', $run->project->id)
            ->select('path', 'label')
            ->get()
            ->map(static fn ($r) => [
                'path' => rtrim((string) $r->path, '/'),
                'label' => $r->label,
            ])
            ->sortByDesc(static fn (array $p): int => strlen($p['path']))
            ->values()
            ->all();
    }

    /**
     * @param  list<array{path: string, label: ?string}>  $projectPaths
     */
    private function labelForPath(string $wd, array $projectPaths): ?string
    {
        if ($wd === '') {
            return null;
        }
        foreach ($projectPaths as $p) {
            if ($p['path'] === '') {
                continue;
            }
            if ($wd === $p['path'] || str_starts_with($wd, $p['path'].'/')) {
                return $p['label'];
            }
        }

        return null;
    }

    /**
     * Last-resort label when no project_path matches: use the repo root's
     * basename (the segment before any `/.team/worktrees/...` suffix), so
     * each PR button still shows a recognisable repo name instead of
     * a bare "PR" tag.
     */
    private function fallbackLabelForPath(string $wd): string
    {
        if ($wd === '') {
            return 'PR';
        }
        $root = $wd;
        if (($pos = strpos($wd, '/.team/worktrees/')) !== false) {
            $root = substr($wd, 0, $pos);
        }
        $base = basename(rtrim($root, '/'));

        return $base !== '' ? $base : 'PR';
    }

    /**
     * Render the plain-language version of a log row for the runs/show
     * page. Strips the internal `[ai-team]` prefix and, when the row
     * carries a recognised action code, replaces the raw message with
     * the static template from ActivityLogFormatter. The DB row itself
     * is never mutated — only the displayed value here.
     */
    private function humanLogMessage(AgentLog $log, ?string $previousAction): string
    {
        $action = $log->action;

        if ($action !== null && $action !== '') {
            return ActivityLogFormatter::format(
                $action,
                ($log->context ?? []) + ['role' => $log->agent_role],
                $previousAction,
                seed: (int) $log->id,
            );
        }

        return AiTeamLog::stripBrandPrefix((string) $log->message);
    }

    /**
     * For each log row in the batch, look up the action of the
     * immediately preceding agent_log entry on the same run so the
     * formatter can pick the right template variant (e.g. pm.planning
     * has a different opening when it directly follows task.assigned).
     *
     * @param  iterable<AgentLog>  $logs
     * @return array<int, ?string> log id => previous action code
     */
    private function previousActionsForRunLogs(int $runId, iterable $logs): array
    {
        $ids = [];
        foreach ($logs as $log) {
            $ids[] = $log->id;
        }
        if ($ids === []) {
            return [];
        }

        $minId = min($ids);

        $rows = AgentLog::query()
            ->where('run_id', $runId)
            ->where('id', '>=', $minId - 1)
            ->orderBy('id')
            ->get(['id', 'action']);

        $previousByRowId = [];
        $previousAction = AgentLog::query()
            ->where('run_id', $runId)
            ->where('id', '<', $minId)
            ->whereNotNull('action')
            ->orderByDesc('id')
            ->value('action');

        foreach ($rows as $row) {
            $previousByRowId[$row->id] = $previousAction;
            if ($row->action !== null && $row->action !== '') {
                $previousAction = $row->action;
            }
        }

        return $previousByRowId;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Agents\Role;
use App\Http\Controllers\Controller;
use App\Models\AgentLog;
use App\Models\Project;
use App\Models\Run;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class RunController extends Controller
{
    public function logsStream(Request $request, Run $run): JsonResponse
    {
        $sinceId = (int) $request->query('since_id', 0);
        $limit   = max(1, min(100, (int) $request->query('limit', 40)));

        $query = AgentLog::query()
            ->forRun($run->id)
            ->forRole($request->query('role') ?: null)
            ->forLevel($request->query('level') ?: null)
            ->forAction($request->query('action') ?: null);

        if ($taskRunId = (int) $request->query('task_run_id')) {
            $query->where('task_run_id', $taskRunId);
        }

        if ($sinceId > 0) {
            $query->where('id', '>', $sinceId);
        }

        $logs = $query->orderBy('id', $sinceId > 0 ? 'asc' : 'desc')
            ->limit($limit)
            ->get();

        $run->refresh();
        $run->load(['tasks' => fn ($q) => $q->orderBy('id')]);

        return response()->json([
            'logs' => $logs->map(fn (AgentLog $log) => [
                'id'               => $log->id,
                'created_at'       => $log->created_at?->toIso8601String(),
                'created_at_human' => $log->created_at?->toDateTimeString(),
                'level'            => $log->level,
                'agent_role'       => $log->agent_role,
                'action'           => $log->action,
                'message'          => $log->message,
                'context'          => $log->context,
            ])->values(),
            'max_id' => (int) (AgentLog::query()->forRun($run->id)->max('id') ?? 0),
            'run' => [
                'status'     => $run->status,
                'pr_url'     => $run->pr_url,
                'updated_at' => $run->updated_at?->toIso8601String(),
                'summary'    => $run->summary,
            ],
            'tasks' => $run->tasks->map(fn ($tr) => [
                'id'          => $tr->id,
                'task_id'     => $tr->task_id,
                'role'        => $tr->role,
                'title'       => $tr->title,
                'status'      => $tr->status,
                'started_at'  => $tr->started_at?->toIso8601String(),
                'finished_at' => $tr->finished_at?->toIso8601String(),
            ])->values(),
        ]);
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
            'runs'     => $runs,
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'statuses' => [
                Run::STATUS_PENDING,
                Run::STATUS_RUNNING,
                Run::STATUS_PAUSED,
                Run::STATUS_COMPLETED,
                Run::STATUS_FAILED,
            ],
            'filters' => [
                'status'     => $status ?? '',
                'project_id' => $request->query('project_id', ''),
                'q'          => $needle ?? '',
            ],
        ]);
    }

    public function show(Request $request, Run $run): View
    {
        $run->load(['project', 'tasks' => fn ($q) => $q->orderBy('id')]);

        $logsQuery = AgentLog::query()
            ->forRun($run->id)
            ->forRole($request->query('role') ?: null)
            ->forLevel($request->query('level') ?: null)
            ->forAction($request->query('action') ?: null)
            ->latest('id');

        if ($taskRunId = (int) $request->query('task_run_id')) {
            $logsQuery->where('task_run_id', $taskRunId);
        }

        $logs = $logsQuery->paginate(25, ['*'], 'logs')->withQueryString();

        $availableActions = AgentLog::query()
            ->forRun($run->id)
            ->whereNotNull('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        return view('admin.runs.show', [
            'run'              => $run,
            'logs'             => $logs,
            'roles'            => Role::cases(),
            'availableActions' => $availableActions,
            'filters' => [
                'role'        => (string) $request->query('role', ''),
                'level'       => (string) $request->query('level', ''),
                'action'      => (string) $request->query('action', ''),
                'task_run_id' => (string) $request->query('task_run_id', ''),
            ],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Agents\Role;
use App\Http\Controllers\Controller;
use App\Models\AgentLog;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class LogController extends Controller
{
    public function stream(Request $request): JsonResponse
    {
        $sinceId = (int) $request->query('since_id', 0);
        $limit   = max(1, min(100, (int) $request->query('limit', 40)));

        $query = AgentLog::query()
            ->forRole($request->query('role') ?: null)
            ->forLevel($request->query('level') ?: null)
            ->forAction($request->query('action') ?: null);

        if ($needle = trim((string) $request->query('q', ''))) {
            $query->where(function ($q) use ($needle): void {
                $q->where('message', 'like', "%{$needle}%")
                    ->orWhere('issue_key', 'like', "%{$needle}%");
            });
        }

        if ($runId = (int) $request->query('run_id')) {
            $query->where('run_id', $runId);
        }

        if ($projectId = (int) $request->query('project_id')) {
            $query->where('project_id', $projectId);
        }

        if ($sinceId > 0) {
            $query->where('id', '>', $sinceId);
        }

        $logs = $query->with(['run'])
            ->orderBy('id', $sinceId > 0 ? 'asc' : 'desc')
            ->limit($limit)
            ->get();

        return response()->json([
            'logs' => $logs->map(fn (AgentLog $log) => $this->serialize($log))->values(),
            'max_id' => (int) (AgentLog::max('id') ?? 0),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function serialize(AgentLog $log): array
    {
        return [
            'id'         => $log->id,
            'created_at' => $log->created_at?->toIso8601String(),
            'created_at_human' => $log->created_at?->toDateTimeString(),
            'level'      => $log->level,
            'agent_role' => $log->agent_role,
            'action'     => $log->action,
            'issue_key'  => $log->issue_key,
            'run_id'     => $log->run_id,
            'message'    => $log->message,
            'context'    => $log->context,
            'run_url'    => $log->run_id ? route('admin.runs.show', $log->run_id) : null,
        ];
    }

    public function index(Request $request): View
    {
        $query = AgentLog::query()
            ->forRole($request->query('role') ?: null)
            ->forLevel($request->query('level') ?: null)
            ->forAction($request->query('action') ?: null)
            ->latest('id');

        if ($needle = trim((string) $request->query('q', ''))) {
            $query->where(function ($q) use ($needle): void {
                $q->where('message', 'like', "%{$needle}%")
                    ->orWhere('issue_key', 'like', "%{$needle}%");
            });
        }

        if ($runId = (int) $request->query('run_id')) {
            $query->where('run_id', $runId);
        }

        if ($projectId = (int) $request->query('project_id')) {
            $query->where('project_id', $projectId);
        }

        $logs = $query->with(['run', 'taskRun', 'agent'])->paginate(40)->withQueryString();

        $availableActions = AgentLog::query()
            ->whereNotNull('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        $projects = Project::query()->orderBy('name')->get(['id', 'name']);

        return view('admin.logs.index', [
            'logs'             => $logs,
            'roles'            => Role::cases(),
            'availableActions' => $availableActions,
            'projects'         => $projects,
            'filters' => [
                'role'       => (string) $request->query('role', ''),
                'level'      => (string) $request->query('level', ''),
                'action'     => (string) $request->query('action', ''),
                'q'          => (string) $request->query('q', ''),
                'run_id'     => (string) $request->query('run_id', ''),
                'project_id' => (string) $request->query('project_id', ''),
            ],
        ]);
    }

    public function clear(): RedirectResponse
    {
        $deleted = AgentLog::query()->delete();

        return redirect()->route('admin.logs.index')
            ->with('status', "Cleared {$deleted} log entr" . ($deleted === 1 ? 'y' : 'ies') . '.');
    }
}

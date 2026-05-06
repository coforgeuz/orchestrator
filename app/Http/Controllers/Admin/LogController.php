<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Agents\Role;
use App\Http\Controllers\Controller;
use App\Models\AgentLog;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class LogController extends Controller
{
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
}

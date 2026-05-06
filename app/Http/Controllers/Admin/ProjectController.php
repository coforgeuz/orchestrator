<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\TrackerConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class ProjectController extends Controller
{
    public function index(): View
    {
        return view('admin.projects.index', [
            'projects' => Project::with(['trackerConfig', 'paths', 'agents'])->orderBy('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.projects.form', [
            'project' => new Project(['enabled' => true]),
            'trackers' => TrackerConfig::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $project = Project::create($data);
        return redirect()->route('admin.projects.show', $project)->with('status', "Project '{$project->name}' created.");
    }

    public function show(Project $project): View
    {
        $project->load(['trackerConfig', 'paths', 'agents.driver']);
        return view('admin.projects.show', [
            'project' => $project,
            'availableAgents' => Agent::orderBy('role')->orderBy('name')->get()
                ->reject(fn (Agent $a) => $project->agents->contains('id', $a->id)),
        ]);
    }

    public function edit(Project $project): View
    {
        return view('admin.projects.form', [
            'project' => $project,
            'trackers' => TrackerConfig::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $data = $this->validated($request, $project->id);
        $project->update($data);
        return redirect()->route('admin.projects.show', $project)->with('status', 'Project updated.');
    }

    public function destroy(Project $project): RedirectResponse
    {
        $name = $project->name;
        $project->delete();
        return redirect()->route('admin.projects.index')->with('status', "Project '{$name}' deleted.");
    }

    public function addPath(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string'],
            'label' => ['nullable', 'string', 'max:255'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['is_default'])) {
            $project->paths()->update(['is_default' => false]);
        }

        ProjectPath::create([
            'project_id' => $project->id,
            'path'       => $data['path'],
            'label'      => $data['label'] ?? null,
            'is_default' => (bool) ($data['is_default'] ?? false),
        ]);

        return back()->with('status', 'Path added.');
    }

    public function removePath(Project $project, ProjectPath $path): RedirectResponse
    {
        abort_unless($path->project_id === $project->id, 404);
        $path->delete();
        return back()->with('status', 'Path removed.');
    }

    public function attachAgent(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'agent_ids'   => ['required', 'array', 'min:1'],
            'agent_ids.*' => ['integer', 'exists:agents,id'],
        ]);
        $project->agents()->syncWithoutDetaching($data['agent_ids']);
        $count = count($data['agent_ids']);
        return back()->with('status', $count === 1 ? 'Agent attached.' : "{$count} agents attached.");
    }

    public function detachAgent(Project $project, Agent $agent): RedirectResponse
    {
        $project->agents()->detach($agent->id);
        return back()->with('status', 'Agent detached.');
    }

    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name'                => ['required', 'string', 'max:255', Rule::unique('projects', 'name')->ignore($id)],
            'tracker_config_id'   => ['required', 'integer', 'exists:tracker_configs,id'],
            'tracker_project_key' => ['required', 'string', 'max:255'],
            'jql_template'        => ['nullable', 'string'],
            'min_priorities'      => ['nullable', 'string'],
            'enabled'             => ['nullable', 'boolean'],
        ]);

        $data['tracker_project_key'] = strtoupper($data['tracker_project_key']);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);

        if (! empty($data['min_priorities'])) {
            $data['min_priorities'] = array_values(array_filter(
                array_map('trim', explode(',', (string) $data['min_priorities'])),
                static fn ($s) => $s !== '',
            )) ?: null;
        } else {
            $data['min_priorities'] = null;
        }

        return $data;
    }
}

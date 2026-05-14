<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Agents\Role;
use App\GitHub\DefaultBranchResolver;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentTrackerIdentity;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\Run;
use App\Models\TaskRun;
use App\Models\TrackerConfig;
use App\Support\DefaultSkills;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class ProjectController extends Controller
{
    public function __construct(private readonly DefaultBranchResolver $defaultBranches) {}

    public function index(): View
    {
        return view('admin.projects.index', [
            'projects' => Project::with(['trackerConfig', 'paths', 'agents'])->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $project = Project::create($data);

        return redirect()->route('admin.projects.edit', $project)
            ->with('status', "Project '{$project->name}' created — now add working directories and agents.");
    }

    public function show(Project $project): RedirectResponse
    {
        // The project form is the single management surface — redirect to it.
        return redirect()->route('admin.projects.edit', $project);
    }

    public function edit(Project $project): View
    {
        return view('admin.projects.form', $this->formContext($project));
    }

    public function create(): View
    {
        return view('admin.projects.form', $this->formContext(new Project(['enabled' => true])));
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $data = $this->validated($request, $project->id);
        $project->update($data);

        return redirect()->route('admin.projects.edit', $project)->with('status', 'Project updated.');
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
            'path' => ['required', 'string', $this->writableDirectoryRule()],
            'label' => ['nullable', 'string', 'max:255'],
            'base_branch' => ['nullable', 'string', 'max:255'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['is_default'])) {
            $project->paths()->update(['is_default' => false]);
        }

        ProjectPath::create([
            'project_id' => $project->id,
            'path' => $data['path'],
            'label' => $data['label'] ?? null,
            'base_branch' => $this->normaliseBaseBranch($data['base_branch'] ?? null),
            'is_default' => (bool) ($data['is_default'] ?? false),
        ]);

        return back()->with('status', 'Path added.');
    }

    public function updatePath(Request $request, Project $project, ProjectPath $path): RedirectResponse
    {
        abort_unless($path->project_id === $project->id, 404);

        $data = $request->validate([
            'path' => ['required', 'string'],
            'label' => ['nullable', 'string', 'max:255'],
            'base_branch' => ['nullable', 'string', 'max:255'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $makeDefault = (bool) ($data['is_default'] ?? false);

        if ($makeDefault) {
            $project->paths()->where('id', '!=', $path->id)->update(['is_default' => false]);
        }

        $path->update([
            'path' => $data['path'],
            'label' => $data['label'] ?? null,
            'base_branch' => $this->normaliseBaseBranch($data['base_branch'] ?? null),
            'is_default' => $makeDefault,
        ]);

        return back()->with('status', 'Path updated.');
    }

    public function removePath(Project $project, ProjectPath $path): RedirectResponse
    {
        abort_unless($path->project_id === $project->id, 404);
        $path->delete();

        return back()->with('status', 'Path removed.');
    }

    /**
     * Apply path / label / default edits to every working directory on the
     * project in a single round-trip from the inline bulk table. Mirrors
     * `bulkUpdateAgents` so the two sections share the same UX.
     */
    public function bulkUpdatePaths(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'paths' => ['nullable', 'array'],
            'paths.*.path' => ['required', 'string', $this->writableDirectoryRule()],
            'paths.*.label' => ['nullable', 'string', 'max:255'],
            'paths.*.base_branch' => ['nullable', 'string', 'max:255'],
            'new_paths' => ['nullable', 'array'],
            'new_paths.*.path' => ['required', 'string', $this->writableDirectoryRule()],
            'new_paths.*.label' => ['nullable', 'string', 'max:255'],
            'new_paths.*.base_branch' => ['nullable', 'string', 'max:255'],
            'default_key' => ['nullable', 'string'],
        ]);

        $existingRows = $data['paths'] ?? [];
        $newRows = $data['new_paths'] ?? [];
        $defaultKey = $data['default_key'] ?? null;

        $existingIds = array_map('intval', array_keys($existingRows));
        $owned = $project->paths()->whereIn('id', $existingIds)->get()->keyBy('id');

        $updated = 0;
        $created = 0;

        DB::transaction(function () use ($project, $existingRows, $newRows, $owned, $defaultKey, &$updated, &$created): void {
            $resolvedDefaultId = null;

            foreach ($existingRows as $rawId => $row) {
                $id = (int) $rawId;
                if (! isset($owned[$id])) {
                    continue;
                }
                $owned[$id]->update([
                    'path' => $row['path'],
                    'label' => $row['label'] ?? null,
                    'base_branch' => $this->normaliseBaseBranch($row['base_branch'] ?? null),
                ]);
                $updated++;
                if ($defaultKey === (string) $id) {
                    $resolvedDefaultId = $id;
                }
            }

            foreach ($newRows as $rawKey => $row) {
                $created_path = ProjectPath::create([
                    'project_id' => $project->id,
                    'path' => $row['path'],
                    'label' => $row['label'] ?? null,
                    'base_branch' => $this->normaliseBaseBranch($row['base_branch'] ?? null),
                    'is_default' => false,
                ]);
                $created++;
                if ($defaultKey === 'new:'.$rawKey) {
                    $resolvedDefaultId = $created_path->id;
                }
            }

            if ($resolvedDefaultId !== null) {
                $project->paths()->where('id', '!=', $resolvedDefaultId)->update(['is_default' => false]);
                $project->paths()->where('id', $resolvedDefaultId)->update(['is_default' => true]);
            } else {
                $project->paths()->update(['is_default' => false]);
            }
        });

        $msg = "Saved {$updated} path(s)";
        if ($created > 0) {
            $msg .= ", added {$created}";
        }
        $msg .= '.';

        return redirect()->route('admin.projects.edit', $project)->with('status', $msg);
    }

    // ---- Agent management (project-scoped, path-level) -----------------

    public function attachAgent(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'agent_id' => ['required', 'integer', 'exists:agents,id'],
            'project_path_ids' => ['nullable', 'array'],
            'project_path_ids.*' => ['integer', 'exists:project_paths,id'],
        ]);

        $pathIds = $data['project_path_ids'] ?? [];
        $this->ensurePathsBelongToProject($project, $pathIds);
        $this->syncAgentPaths($project, (int) $data['agent_id'], $pathIds);

        return back()->with('status', 'Agent attached.');
    }

    public function detachAgent(Project $project, Agent $agent): RedirectResponse
    {
        DB::table('agent_project_path')
            ->where('agent_id', $agent->id)
            ->where('project_id', $project->id)
            ->delete();

        return back()->with('status', 'Agent detached.');
    }

    public function storeAgent(Request $request, Project $project): RedirectResponse
    {
        $data = $this->validatedAgent($request, null);
        $pathIds = $data['project_path_ids'] ?? [];
        unset($data['project_path_ids']);

        $this->ensurePathsBelongToProject($project, $pathIds);

        $agent = Agent::create($data);
        $this->syncAgentPaths($project, $agent->id, $pathIds);

        return redirect()->route('admin.projects.edit', $project)
            ->with('status', "Agent '{$agent->name}' created.");
    }

    public function updateAgent(Request $request, Project $project, Agent $agent): RedirectResponse
    {
        $data = $this->validatedAgent($request, $agent->id);
        $pathIds = $data['project_path_ids'] ?? [];
        unset($data['project_path_ids']);

        $this->ensurePathsBelongToProject($project, $pathIds);

        $agent->update($data);
        $this->syncAgentPaths($project, $agent->id, $pathIds);

        return redirect()->route('admin.projects.edit', $project)
            ->with('status', "Agent '{$agent->name}' updated.");
    }

    /**
     * Apply label / path / enabled edits to many agents in one round-trip
     * from the inline table in the project form. Each row is keyed by
     * agent id; only the agents present in the payload are touched, and
     * only the agents currently attached to this project may be edited.
     */
    public function bulkUpdateAgents(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'agents' => ['required', 'array'],
            'agents.*.labels' => ['nullable', 'string'],
            'agents.*.enabled' => ['nullable', 'boolean'],
            'agents.*.project_path_ids' => ['nullable', 'array'],
            'agents.*.project_path_ids.*' => ['integer', 'exists:project_paths,id'],
        ]);

        $agentIds = array_map('intval', array_keys($data['agents']));
        $attachedIds = DB::table('agent_project_path')
            ->where('project_id', $project->id)
            ->whereIn('agent_id', $agentIds)
            ->pluck('agent_id')
            ->unique()
            ->all();

        $touched = 0;
        DB::transaction(function () use ($project, $data, $attachedIds, &$touched): void {
            $agents = Agent::whereIn('id', $attachedIds)->get()->keyBy('id');

            foreach ($data['agents'] as $rawId => $row) {
                $id = (int) $rawId;
                if (! isset($agents[$id])) {
                    continue;
                }

                $pathIds = $row['project_path_ids'] ?? [];
                $this->ensurePathsBelongToProject($project, $pathIds);

                $agents[$id]->update([
                    'labels' => $this->parseLabels($row['labels'] ?? null),
                    'enabled' => (bool) ($row['enabled'] ?? false),
                ]);

                $this->syncAgentPaths($project, $id, $pathIds);
                $touched++;
            }
        });

        return redirect()->route('admin.projects.edit', $project)
            ->with('status', "Updated {$touched} agent(s).");
    }

    public function destroyAgent(Project $project, Agent $agent): RedirectResponse
    {
        $name = $agent->name;
        $agent->delete();

        return redirect()->route('admin.projects.edit', $project)
            ->with('status', "Agent '{$name}' deleted.");
    }

    public function seedDefaultAgents(Project $project): RedirectResponse
    {
        $pathIds = $project->paths()->pluck('id')->all();

        $defaultDriver = AiDriver::where('is_default', true)->where('enabled', true)->first()
            ?? AiDriver::where('enabled', true)->orderBy('id')->first();

        $created = 0;
        $attached = 0;

        foreach (DefaultSkills::all() as $roleValue => $skill) {
            $name = "default-{$roleValue}";
            $agent = Agent::where('name', $name)->first();
            if ($agent === null) {
                $role = Role::from($roleValue);
                $agent = Agent::create([
                    'name' => $name,
                    'role' => $role->value,
                    'skill' => $skill,
                    'class_override' => null,
                    'driver_id' => $defaultDriver?->id,
                    'enabled' => true,
                ]);
                $created++;
            }

            // PM is delegation-only — never bind it to a path even when the
            // project has them. Workers get attached to all paths so a fresh
            // seed gives them somewhere to operate.
            $rolePaths = $roleValue === Role::ProjectManager->value ? [] : $pathIds;
            $this->syncAgentPaths($project, $agent->id, $rolePaths, replaceExisting: false);
            $attached++;
        }

        $msg = "Seeded {$attached} default agent(s) on this project";
        if ($created > 0) {
            $msg .= " (created {$created} new)";
        }
        if (empty($pathIds)) {
            $msg .= ' (no paths configured — workers will need a path before they can run)';
        }
        $msg .= '.';

        return back()->with('status', $msg);
    }

    // ---- Agent identity management (nested under project agents) -------

    public function storeAgentIdentity(Request $request, Project $project, Agent $agent): RedirectResponse
    {
        $this->ensureAgentInProject($project, $agent);

        $data = $request->validate([
            'tracker_config_id' => ['required', 'integer', 'exists:tracker_configs,id'],
            'email' => ['nullable', 'string', 'max:255'],
            'api_token' => ['nullable', 'string'],
            'account_id' => ['nullable', 'string', 'max:255'],
        ]);

        AgentTrackerIdentity::updateOrCreate(
            ['agent_id' => $agent->id, 'tracker_config_id' => $data['tracker_config_id']],
            [
                'email' => $data['email'] ?? null,
                'api_token' => $data['api_token'] ?? null,
                'account_id' => $data['account_id'] ?? null,
            ],
        );

        return back()->with('status', 'Identity saved.');
    }

    public function updateAgentIdentity(Request $request, Project $project, Agent $agent, AgentTrackerIdentity $identity): RedirectResponse
    {
        $this->ensureAgentInProject($project, $agent);
        abort_unless($identity->agent_id === $agent->id, 404);

        $data = $request->validate([
            'email' => ['nullable', 'string', 'max:255'],
            'api_token' => ['nullable', 'string'],
            'account_id' => ['nullable', 'string', 'max:255'],
        ]);

        // Empty token means "keep existing" — drop it so we don't overwrite.
        if (empty($data['api_token'])) {
            unset($data['api_token']);
        }

        $identity->update($data);

        return back()->with('status', 'Identity updated.');
    }

    public function destroyAgentIdentity(Project $project, Agent $agent, AgentTrackerIdentity $identity): RedirectResponse
    {
        $this->ensureAgentInProject($project, $agent);
        abort_unless($identity->agent_id === $agent->id, 404);
        $identity->delete();

        return back()->with('status', 'Identity removed.');
    }

    // ---- Helpers --------------------------------------------------------

    /**
     * Build the variables the form view needs. For a fresh (unsaved)
     * project, the agent/path collections are empty — the form hides
     * those sections until the project is saved.
     */
    private function formContext(Project $project): array
    {
        $context = [
            'project' => $project,
            'trackers' => TrackerConfig::orderBy('name')->get(),
            'agents' => collect(),
            'agentPathMap' => [],
            'availableAgents' => collect(),
            'drivers' => AiDriver::orderBy('name')->get(),
            'roles' => Role::cases(),
            'defaultSkillMap' => DefaultSkills::all(),
            'availableTrackers' => TrackerConfig::orderBy('name')->get(),
            'workingRoles' => [],
            'pathDefaultBranches' => [],
        ];

        if (! $project->exists) {
            return $context;
        }

        $project->load(['trackerConfig', 'paths']);

        $pathDefaultBranches = [];
        foreach ($project->paths as $p) {
            $pathDefaultBranches[$p->id] = $this->defaultBranches->resolve((string) $p->path);
        }
        $context['pathDefaultBranches'] = $pathDefaultBranches;

        $attachedAgentIds = DB::table('agent_project_path')
            ->where('project_id', $project->id)
            ->pluck('agent_id')
            ->unique()
            ->all();

        $agents = Agent::with(['driver', 'identities.trackerConfig', 'projectPaths'])
            ->whereIn('id', $attachedAgentIds)
            ->orderBy('role')
            ->orderBy('name')
            ->get();

        $agentPathMap = [];
        foreach ($agents as $agent) {
            $agentPathMap[$agent->id] = $agent->projectPaths
                ->where('project_id', $project->id)
                ->pluck('id')
                ->all();
        }

        $context['agents'] = $agents;
        $context['agentPathMap'] = $agentPathMap;
        $context['availableAgents'] = Agent::orderBy('role')->orderBy('name')
            ->whereNotIn('id', $attachedAgentIds)
            ->get();
        $context['workingRoles'] = $this->workingRolesFor($project);

        return $context;
    }

    /**
     * Roles that have an in-flight TaskRun on a running Run for this
     * project. Used by the form to pulse the matching agent rows.
     *
     * @return array<string, true>
     */
    private function workingRolesFor(Project $project): array
    {
        $roles = TaskRun::query()
            ->whereIn('status', [TaskRun::STATUS_RUNNING])
            ->whereExists(function ($q) use ($project): void {
                $q->selectRaw('1')
                    ->from('runs')
                    ->whereColumn('runs.id', 'task_runs.run_id')
                    ->where('runs.project_id', $project->id)
                    ->whereIn('runs.status', [Run::STATUS_RUNNING]);
            })
            ->pluck('role')
            ->all();

        return array_fill_keys(array_filter($roles, static fn ($r) => is_string($r) && $r !== ''), true);
    }

    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('projects', 'name')->ignore($id)],
            'tracker_config_id' => ['required', 'integer', 'exists:tracker_configs,id'],
            'tracker_project_key' => ['required', 'string', 'max:255'],
            'jql_template' => ['nullable', 'string'],
            'min_priorities' => ['nullable', 'string'],
            'enabled' => ['nullable', 'boolean'],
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

    private function validatedAgent(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('agents', 'name')->ignore($id)],
            'role' => ['required', Rule::in(array_map(fn (Role $r) => $r->value, Role::cases()))],
            'skill' => ['required', 'string'],
            'labels' => ['nullable', 'string'],
            'class_override' => ['nullable', 'string', 'max:255'],
            'driver_id' => ['nullable', 'integer', 'exists:ai_drivers,id'],
            'enabled' => ['nullable', 'boolean'],
            'project_path_ids' => ['nullable', 'array'],
            'project_path_ids.*' => ['integer', 'exists:project_paths,id'],
        ]);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);
        $data['driver_id'] = $data['driver_id'] ?: null;
        $data['class_override'] = $data['class_override'] ?: null;
        $data['labels'] = $this->parseLabels($data['labels'] ?? null);

        return $data;
    }

    /**
     * Comma-separated string from the form → trimmed, deduped list, or
     * null when empty. Stored as JSON on the agent row.
     */
    private function parseLabels(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $items = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $s): bool => $s !== '',
        )));

        return $items !== [] ? $items : null;
    }

    /**
     * Validation closure for working-directory paths submitted via the form.
     *
     * The path must exist on disk, be a directory, and be writable by the
     * web user. Worktree creation handles git repos, so we deliberately do
     * not require a `.git` subdirectory — workers just need a writable cwd.
     */
    private function writableDirectoryRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || $value === '') {
                $fail('Path must be an existing, writable directory.');

                return;
            }

            if (! File::exists($value) || ! File::isDirectory($value) || ! is_writable($value)) {
                $fail('Path must be an existing, writable directory.');
            }
        };
    }

    private function normaliseBaseBranch(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function ensurePathsBelongToProject(Project $project, array $pathIds): void
    {
        if ($pathIds === []) {
            return;
        }
        $valid = $project->paths()->whereIn('id', $pathIds)->pluck('id')->all();
        abort_unless(count($valid) === count($pathIds), 422, 'One or more paths do not belong to this project.');
    }

    private function ensureAgentInProject(Project $project, Agent $agent): void
    {
        $exists = DB::table('agent_project_path')
            ->where('agent_id', $agent->id)
            ->where('project_id', $project->id)
            ->exists();
        abort_unless($exists, 404);
    }

    private function syncAgentPaths(Project $project, int $agentId, array $pathIds, bool $replaceExisting = true): void
    {
        DB::transaction(function () use ($project, $agentId, $pathIds, $replaceExisting): void {
            if ($replaceExisting) {
                DB::table('agent_project_path')
                    ->where('agent_id', $agentId)
                    ->where('project_id', $project->id)
                    ->delete();
            }

            $now = now();

            // No paths selected → record project membership without a path.
            // Used for delegation-only roles (e.g. PM) that don't need a cwd.
            if ($pathIds === []) {
                $exists = DB::table('agent_project_path')
                    ->where('agent_id', $agentId)
                    ->where('project_id', $project->id)
                    ->whereNull('project_path_id')
                    ->exists();

                if (! $exists) {
                    DB::table('agent_project_path')->insert([
                        'agent_id' => $agentId,
                        'project_id' => $project->id,
                        'project_path_id' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                return;
            }

            // Path-bound rows: drop any prior null-membership row so the agent
            // doesn't carry a stale "no path" link alongside real attachments.
            DB::table('agent_project_path')
                ->where('agent_id', $agentId)
                ->where('project_id', $project->id)
                ->whereNull('project_path_id')
                ->delete();

            foreach ($pathIds as $pathId) {
                DB::table('agent_project_path')->updateOrInsert(
                    [
                        'agent_id' => $agentId,
                        'project_path_id' => (int) $pathId,
                    ],
                    [
                        'project_id' => $project->id,
                        'updated_at' => $now,
                        'created_at' => $now,
                    ],
                );
            }
        });
    }
}

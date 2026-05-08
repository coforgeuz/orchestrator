@extends('layouts.admin')
@section('title', $project->exists ? 'Edit project — ' . $project->name : 'New project')
@section('content')

<style>
.agent-pulse {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #22c55e;
    margin-right: 6px;
    box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.7);
    animation: agent-pulse 1.6s infinite;
    vertical-align: middle;
}
@keyframes agent-pulse {
    0%   { box-shadow: 0 0 0 0   rgba(34, 197, 94, 0.7); }
    70%  { box-shadow: 0 0 0 10px rgba(34, 197, 94, 0);   }
    100% { box-shadow: 0 0 0 0   rgba(34, 197, 94, 0);   }
}

.agents-bulk-table td { vertical-align: middle; }
.agents-bulk-table input[type="text"] { width: 100%; }

.path-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 6px;
}
.path-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 8px;
    border: 1px solid #d6d9e0;
    border-radius: 999px;
    background: #f7f8fa;
    font-size: 12px;
    cursor: pointer;
    user-select: none;
}
.path-chip:hover { background: #eef0f3; }
.path-chip input { margin: 0; }
.path-chip:has(input:checked) {
    background: #e6f0fb;
    border-color: #2461c4;
    color: #1d4fa1;
}

.agent-detail-panel {
    border: 1px solid #e5e7eb;
    border-radius: 6px;
    padding: 12px 16px;
    margin-top: 14px;
    background: #fcfcfd;
}
</style>

{{-- ============= Project basics ============= --}}
<div class="card">
    <div class="card-head">
        <h1 style="margin:0;">{{ $project->exists ? 'Edit project' : 'New project' }}</h1>
        <a class="btn" href="{{ route('admin.projects.index') }}">Back</a>
    </div>

    <form method="POST" action="{{ $project->exists ? route('admin.projects.update', $project) : route('admin.projects.store') }}">
        @csrf
        @if ($project->exists) @method('PUT') @endif

        <div class="row">
            <div class="field">
                <label>Name</label>
                <input type="text" name="name" value="{{ old('name', $project->name) }}" required>
            </div>
            <div class="field">
                <label>Tracker config</label>
                <select name="tracker_config_id" required>
                    <option value="">— choose —</option>
                    @foreach ($trackers as $t)
                        <option value="{{ $t->id }}" @selected(old('tracker_config_id', $project->tracker_config_id) == $t->id)>
                            {{ $t->name }} ({{ $t->type }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label>Tracker project key</label>
                <input type="text" name="tracker_project_key" value="{{ old('tracker_project_key', $project->tracker_project_key) }}" required placeholder="KAN">
            </div>
        </div>

        <div class="row">
            <div class="field full">
                <label>JQL template (optional)</label>
                <textarea name="jql_template" rows="3" style="min-height:80px;">{{ old('jql_template', $project->jql_template) }}</textarea>
                <div class="help">Override the tracker's default. Use <code>{project}</code> as a placeholder.</div>
            </div>
        </div>

        <div class="row">
            <div class="field full">
                <label>Min priorities (comma-separated)</label>
                <input type="text" name="min_priorities" value="{{ old('min_priorities', is_array($project->min_priorities ?? null) ? implode(',', $project->min_priorities) : '') }}" placeholder="Highest,High,Medium">
            </div>
            <div class="field">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $project->enabled ?? true))> Enabled</label>
            </div>
        </div>

        <div class="submit-row">
            <button type="submit" class="btn primary">{{ $project->exists ? 'Save project' : 'Create project' }}</button>
            <a href="{{ route('admin.projects.index') }}" class="btn">Cancel</a>
        </div>
    </form>
</div>

@if (! $project->exists)
    <div class="card" style="background:#fafbfc;">
        <p style="margin:0; color:#6b7280;">
            Save the project first — then you can add working directories, agents (with per-agent path attachment), and tracker identities below.
        </p>
    </div>
@endif

@if ($project->exists)

{{-- ============= Working directories ============= --}}
<div class="card">
    <h2 style="margin-top:0;">Working directories</h2>

    @foreach ($project->paths as $p)
        <form id="path-{{ $p->id }}" method="POST" action="{{ route('admin.projects.paths.update', [$project, $p]) }}">
            @csrf @method('PUT')
        </form>
        <form id="path-del-{{ $p->id }}" method="POST" action="{{ route('admin.projects.paths.destroy', [$project, $p]) }}" onsubmit="return confirm('Remove path?');">
            @csrf @method('DELETE')
        </form>
    @endforeach

    <table>
        <thead><tr><th>Path</th><th>Label</th><th>Default</th><th></th></tr></thead>
        <tbody>
        @forelse ($project->paths as $p)
            <tr>
                <td><input form="path-{{ $p->id }}" type="text" name="path" value="{{ $p->path }}" required></td>
                <td><input form="path-{{ $p->id }}" type="text" name="label" value="{{ $p->label }}"></td>
                <td><label><input form="path-{{ $p->id }}" type="checkbox" name="is_default" value="1" @checked($p->is_default)> default</label></td>
                <td class="actions">
                    <button form="path-{{ $p->id }}" type="submit" class="btn sm primary">Save</button>
                    <button form="path-del-{{ $p->id }}" type="submit" class="btn sm danger">Remove</button>
                </td>
            </tr>
        @empty
            <tr><td colspan="4" style="color:#6b7280;">No paths attached.</td></tr>
        @endforelse
        </tbody>
    </table>

    <form method="POST" action="{{ route('admin.projects.paths.store', $project) }}" style="margin-top:14px;">
        @csrf
        <div class="row">
            <div class="field">
                <label>Path</label>
                <input type="text" name="path" required placeholder="/abs/path/to/repo">
            </div>
            <div class="field">
                <label>Label</label>
                <input type="text" name="label" placeholder="optional">
            </div>
            <div class="field" style="flex:0 0 auto;">
                <label><input type="checkbox" name="is_default" value="1"> Default</label>
            </div>
            <div class="field" style="flex:0 0 auto; align-self:flex-end;">
                <button type="submit" class="btn primary">Add path</button>
            </div>
        </div>
    </form>
</div>

{{-- ============= Agents ============= --}}
<div class="card">
    <div class="card-head">
        <h2 style="margin:0;">Agents</h2>
        <div>
            <form method="POST" action="{{ route('admin.projects.agents.seed-defaults', $project) }}" style="display:inline;"
                  onsubmit="return confirm('Seed default agents (one per role) and attach them to all paths in this project?');">
                @csrf
                <button type="submit" class="btn">Seed default agents</button>
            </form>
            <button type="button" class="btn primary" onclick="document.getElementById('agent-create-form').style.display='block'; this.style.display='none';">+ New agent</button>
        </div>
    </div>

    @if ($project->paths->isEmpty())
        <p style="color:#6b7280;">No working directories yet — agents created here will be attached to the project but won't have a cwd. That's fine for delegation-only roles like PM; workers (backend/frontend/qa) need a path before they can do anything.</p>
    @endif

    @if ($agents->isNotEmpty())
        <form method="POST" action="{{ route('admin.projects.agents.bulk-update', $project) }}" id="agents-bulk-form">
            @csrf @method('PUT')
            <table class="agents-bulk-table">
                <thead>
                    <tr>
                        <th style="width:22%;">Agent</th>
                        <th style="width:8%;">Role</th>
                        <th style="width:22%;">Labels (comma-separated)</th>
                        <th>Working directories</th>
                        <th style="width:80px; text-align:center;">Enabled</th>
                        <th class="actions" style="width:140px;"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($agents as $agent)
                        @php($attachedIds = $agentPathMap[$agent->id] ?? [])
                        <tr class="agent-row">
                            <td>
                                @if (! empty($workingRoles[$agent->role]))
                                    <span class="agent-pulse" title="Working on a task right now"></span>
                                @endif
                                <strong>{{ $agent->name }}</strong>
                                @if (! empty($workingRoles[$agent->role]))
                                    <span class="tag" style="background:#dcfce7;color:#166534;">working…</span>
                                @endif
                            </td>
                            <td><span class="tag">{{ $agent->role }}</span></td>
                            <td>
                                <input type="text"
                                       name="agents[{{ $agent->id }}][labels]"
                                       value="{{ is_array($agent->labels ?? null) ? implode(',', $agent->labels) : '' }}"
                                       placeholder="backend,api"
                                       style="width:100%;">
                            </td>
                            <td>
                                @if ($project->paths->isNotEmpty())
                                    <div class="path-chips">
                                        @foreach ($project->paths as $p)
                                            <label class="path-chip" title="{{ $p->path }}">
                                                <input type="checkbox"
                                                       name="agents[{{ $agent->id }}][project_path_ids][]"
                                                       value="{{ $p->id }}"
                                                       @checked(in_array($p->id, $attachedIds, true))>
                                                <span>{{ $p->label ?: $p->path }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                @else
                                    <span class="muted" style="font-size:12px;">no paths yet</span>
                                @endif
                            </td>
                            <td style="text-align:center;">
                                {{-- Hidden field guarantees a 0 when checkbox unchecked --}}
                                <input type="hidden" name="agents[{{ $agent->id }}][enabled]" value="0">
                                <input type="checkbox" name="agents[{{ $agent->id }}][enabled]" value="1" @checked($agent->enabled)>
                            </td>
                            <td class="actions">
                                <button type="button" class="btn sm" data-agent-edit-toggle="{{ $agent->id }}">Edit</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="submit-row" style="margin-top:14px;">
                <button type="submit" class="btn primary">Save all changes</button>
                <span class="help" style="margin-left:10px;">Edits labels, paths, and enabled-state for every agent at once. Use <em>Edit</em> for skill, role, driver, identities.</span>
            </div>
        </form>

        {{-- Per-agent detail panels (skill / driver / identities / danger zone). --}}
        {{-- Kept outside the bulk form because forms cannot nest. --}}
        @foreach ($agents as $agent)
            @php($attachedIds = $agentPathMap[$agent->id] ?? [])
            <div id="agent-edit-{{ $agent->id }}" class="agent-detail-panel" style="display:none;">
                <div class="card-head" style="margin-top:0;">
                    <h3 style="margin:0;">Edit {{ $agent->name }} <span class="tag">{{ $agent->role }}</span></h3>
                    <button type="button" class="btn sm ghost" data-agent-edit-toggle="{{ $agent->id }}">Close</button>
                </div>

                <form method="POST" action="{{ route('admin.projects.agents.update', [$project, $agent]) }}" style="margin-top:12px;">
                    @csrf @method('PUT')
                    <div class="row">
                        <div class="field">
                            <label>Name</label>
                            <input type="text" name="name" value="{{ $agent->name }}" required>
                        </div>
                        <div class="field">
                            <label>Role</label>
                            <select name="role" required>
                                @foreach ($roles as $r)
                                    <option value="{{ $r->value }}" @selected($agent->role === $r->value)>{{ $r->value }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label>AI driver</label>
                            <select name="driver_id">
                                <option value="">(default)</option>
                                @foreach ($drivers as $d)
                                    <option value="{{ $d->id }}" @selected($agent->driver_id == $d->id)>{{ $d->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    {{-- Mirror labels/paths/enabled here so this form stays self-contained. --}}
                    <div class="row">
                        <div class="field full">
                            <label>Labels (comma-separated)</label>
                            <input type="text" name="labels" value="{{ is_array($agent->labels ?? null) ? implode(',', $agent->labels) : '' }}" placeholder="backend,api">
                        </div>
                    </div>

                    <div class="row">
                        <div class="field full">
                            <label>Class override (optional)</label>
                            <input type="text" name="class_override" value="{{ $agent->class_override }}" placeholder="App\Agents\Roles\YourCustomAgent">
                        </div>
                    </div>

                    <div class="row">
                        <div class="field full">
                            <label>Skill (system prompt)</label>
                            <textarea name="skill" rows="10" required>{{ $agent->skill }}</textarea>
                        </div>
                    </div>

                    <div class="row">
                        <div class="field full">
                            <label>Working directories (paths within this project)</label>
                            @if ($project->paths->isNotEmpty())
                                <select name="project_path_ids[]" multiple size="{{ min(6, max(3, $project->paths->count())) }}">
                                    @foreach ($project->paths as $p)
                                        <option value="{{ $p->id }}" @selected(in_array($p->id, $attachedIds, true))>{{ $p->label ?: $p->path }} — <code>{{ $p->path }}</code></option>
                                    @endforeach
                                </select>
                                <div class="help">Hold ⌘ / Ctrl to multi-select. Empty = delegation-only.</div>
                            @else
                                <p class="help" style="margin:0;">No working directories on this project.</p>
                            @endif
                        </div>
                    </div>

                    <div class="row">
                        <div class="field" style="flex:0 0 auto;">
                            <label><input type="checkbox" name="enabled" value="1" @checked($agent->enabled)> Enabled</label>
                        </div>
                        <div class="field" style="flex:0 0 auto; align-self:flex-end; margin-left:auto;">
                            <button type="submit" class="btn primary">Save changes</button>
                        </div>
                    </div>
                </form>

                {{-- Identities for this agent --}}
                <h3 style="font-size:14px; margin:18px 0 8px;">Tracker identities</h3>

                @foreach ($agent->identities as $i)
                    <form id="ident-{{ $i->id }}" method="POST" action="{{ route('admin.projects.agents.identities.update', [$project, $agent, $i]) }}">
                        @csrf @method('PUT')
                    </form>
                    <form id="ident-del-{{ $i->id }}" method="POST" action="{{ route('admin.projects.agents.identities.destroy', [$project, $agent, $i]) }}" onsubmit="return confirm('Remove identity?');">
                        @csrf @method('DELETE')
                    </form>
                @endforeach

                <table>
                    <thead><tr><th>Tracker</th><th>Email</th><th>Account ID</th><th>Token</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($agent->identities as $i)
                        <tr>
                            <td>{{ $i->trackerConfig?->name }}</td>
                            <td><input form="ident-{{ $i->id }}" type="text" name="email" value="{{ $i->email }}"></td>
                            <td><input form="ident-{{ $i->id }}" type="text" name="account_id" value="{{ $i->account_id }}"></td>
                            <td><input form="ident-{{ $i->id }}" type="password" name="api_token" placeholder="{{ $i->api_token ? '(set — leave blank to keep)' : '(empty)' }}"></td>
                            <td class="actions">
                                <button form="ident-{{ $i->id }}" type="submit" class="btn sm primary">Save</button>
                                <button form="ident-del-{{ $i->id }}" type="submit" class="btn sm danger">Remove</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" style="color:#6b7280;">No identities yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>

                @php($takenTrackerIds = $agent->identities->pluck('tracker_config_id')->all())
                @php($availableTrackersForAgent = $availableTrackers->reject(fn ($t) => in_array($t->id, $takenTrackerIds, true)))
                @if ($availableTrackersForAgent->isNotEmpty())
                    <form method="POST" action="{{ route('admin.projects.agents.identities.store', [$project, $agent]) }}" style="margin-top:10px;">
                        @csrf
                        <h4 style="font-size:13px; margin:0 0 6px;">Add identity</h4>
                        <div class="row">
                            <div class="field">
                                <label>Tracker</label>
                                <select name="tracker_config_id" required>
                                    <option value="">— choose —</option>
                                    @foreach ($availableTrackersForAgent as $t)
                                        <option value="{{ $t->id }}">{{ $t->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label>Email</label>
                                <input type="email" name="email">
                            </div>
                            <div class="field">
                                <label>API token</label>
                                <input type="password" name="api_token" autocomplete="new-password">
                            </div>
                            <div class="field">
                                <label>Account ID</label>
                                <input type="text" name="account_id">
                            </div>
                            <div class="field" style="flex:0 0 auto; align-self:flex-end;">
                                <button class="btn primary">Add</button>
                            </div>
                        </div>
                    </form>
                @endif

                <div style="margin-top:14px; display:flex; gap:8px;">
                    <form method="POST" action="{{ route('admin.projects.agents.detach', [$project, $agent]) }}"
                          onsubmit="return confirm('Detach {{ $agent->name }} from all paths in this project?');">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn sm">Detach from project</button>
                    </form>
                    <form method="POST" action="{{ route('admin.projects.agents.destroy', [$project, $agent]) }}"
                          onsubmit="return confirm('Permanently delete agent {{ $agent->name }}? This removes the agent from every project.');">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn sm danger">Delete agent</button>
                    </form>
                </div>
            </div>
        @endforeach
    @endif

    @if ($agents->isEmpty())
        <p style="color:#6b7280;">No agents on this project yet — click <em>Seed default agents</em> or <em>+ New agent</em>.</p>
    @endif

    {{-- Attach existing agent --}}
    @if ($availableAgents->isNotEmpty())
        <details style="border:1px dashed #e5e7eb; border-radius:6px; margin-top:14px; padding:10px 14px;">
            <summary style="cursor:pointer;">Attach an existing agent</summary>
            <form method="POST" action="{{ route('admin.projects.agents.attach', $project) }}" style="margin-top:10px;">
                @csrf
                <div class="row">
                    <div class="field">
                        <label>Agent</label>
                        <select name="agent_id" required>
                            <option value="">— choose —</option>
                            @foreach ($availableAgents as $a)
                                <option value="{{ $a->id }}">{{ $a->name }} ({{ $a->role }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Working directories</label>
                        @if ($project->paths->isNotEmpty())
                            <select name="project_path_ids[]" multiple size="{{ min(6, max(3, $project->paths->count())) }}">
                                @foreach ($project->paths as $p)
                                    <option value="{{ $p->id }}">{{ $p->label ?: $p->path }} — <code>{{ $p->path }}</code></option>
                                @endforeach
                            </select>
                            <div class="help">Optional. Leave empty for PM / delegation-only roles.</div>
                        @else
                            <p class="help" style="margin:0;">No paths on this project yet — agent will be attached without a cwd.</p>
                        @endif
                    </div>
                    <div class="field" style="flex:0 0 auto; align-self:flex-end;">
                        <button class="btn primary">Attach</button>
                    </div>
                </div>
            </form>
        </details>
    @endif

    {{-- Create new agent (inline) --}}
    <form id="agent-create-form" method="POST" action="{{ route('admin.projects.agents.store', $project) }}"
          style="display:none; border:1px dashed #e5e7eb; border-radius:6px; margin-top:14px; padding:14px;">
            @csrf
            <h3 style="margin:0 0 10px;">New agent</h3>
            <div class="row">
                <div class="field">
                    <label>Name</label>
                    <input type="text" name="name" required>
                </div>
                <div class="field">
                    <label>Role</label>
                    <select name="role" id="new-agent-role" required>
                        <option value="">— choose —</option>
                        @foreach ($roles as $r)
                            <option value="{{ $r->value }}">{{ $r->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label>AI driver</label>
                    <select name="driver_id">
                        <option value="">(default)</option>
                        @foreach ($drivers as $d)
                            <option value="{{ $d->id }}">{{ $d->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="row">
                <div class="field full">
                    <label>Labels (comma-separated)</label>
                    <input type="text" name="labels" placeholder="backend,api">
                    <div class="help">Tickets with a matching Jira label route to this agent. Leave blank to fall through to the PM-default pool.</div>
                </div>
            </div>

            <div class="row">
                <div class="field full">
                    <label>Class override (optional)</label>
                    <input type="text" name="class_override" placeholder="App\Agents\Roles\YourCustomAgent">
                </div>
            </div>

            <div class="row">
                <div class="field full">
                    <label>
                        Skill (system prompt)
                        <button type="button" id="new-agent-load-default" class="btn sm" style="margin-left:8px; font-weight:400; display:none;">Load default for role</button>
                    </label>
                    <textarea name="skill" id="new-agent-skill" rows="10" required></textarea>
                </div>
            </div>

            <div class="row">
                <div class="field full">
                    <label>Working directories (paths within this project)</label>
                    @if ($project->paths->isNotEmpty())
                        <select name="project_path_ids[]" multiple size="{{ min(6, max(3, $project->paths->count())) }}">
                            @foreach ($project->paths as $p)
                                <option value="{{ $p->id }}" @if ($p->is_default) selected @endif>{{ $p->label ?: $p->path }} — <code>{{ $p->path }}</code></option>
                            @endforeach
                        </select>
                        <div class="help">Optional. Leave empty for delegation-only roles (e.g. PM).</div>
                    @else
                        <p class="help" style="margin:0;">No paths on this project — agent will be created without a cwd.</p>
                    @endif
                </div>
            </div>

            <div class="row">
                <div class="field" style="flex:0 0 auto;">
                    <label><input type="checkbox" name="enabled" value="1" checked> Enabled</label>
                </div>
                <div class="field" style="flex:0 0 auto; align-self:flex-end; margin-left:auto;">
                    <button type="submit" class="btn primary">Create agent</button>
                </div>
            </div>
        </form>
</div>

<script>
(function () {
    const defaultSkills = @json($defaultSkillMap);
    const roleSelect = document.getElementById('new-agent-role');
    const skillInput = document.getElementById('new-agent-skill');
    const loadBtn    = document.getElementById('new-agent-load-default');
    if (!roleSelect || !skillInput) return;

    function syncHint() {
        const def = defaultSkills[roleSelect.value];
        loadBtn.style.display = def ? 'inline-block' : 'none';
    }
    roleSelect.addEventListener('change', function () {
        const def = defaultSkills[roleSelect.value];
        if (def && skillInput.value.trim() === '') skillInput.value = def;
        syncHint();
    });
    loadBtn.addEventListener('click', function () {
        const def = defaultSkills[roleSelect.value];
        if (def) skillInput.value = def;
    });
    syncHint();
})();

// Toggle per-agent detail panel from the inline-table "Edit" button.
document.querySelectorAll('[data-agent-edit-toggle]').forEach(btn => {
    btn.addEventListener('click', () => {
        const id = btn.getAttribute('data-agent-edit-toggle');
        const panel = document.getElementById('agent-edit-' + id);
        if (!panel) return;
        const open = panel.style.display !== 'none';
        panel.style.display = open ? 'none' : '';
        if (! open) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
});
</script>

@endif

@endsection

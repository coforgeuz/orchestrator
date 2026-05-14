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

.path-input-group { display: flex; gap: 6px; align-items: stretch; width: 100%; }
.path-input-group input[type="text"] { flex: 1 1 auto; min-width: 0; width: 100%; }
.path-input-group .btn { flex: 0 0 auto; white-space: nowrap; }

.paths-table { table-layout: fixed; width: 100%; }
.paths-table th.col-path  { width: auto; }
.paths-table th.col-label { width: 220px; }
.paths-table th.col-default { width: 90px; text-align: center; }
.paths-table th.col-actions { width: 160px; }
.paths-table td.col-default { text-align: center; }
.paths-table input[type="text"] { width: 100%; }

.dir-picker-backdrop {
    position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55);
    display: none; align-items: center; justify-content: center;
    z-index: 1000;
}
.dir-picker-backdrop.open { display: flex; }
.dir-picker {
    background: #fff; border-radius: 8px; box-shadow: 0 20px 60px rgba(0,0,0,.25);
    width: min(720px, 92vw); max-height: 80vh; display: flex; flex-direction: column;
}
.dir-picker-head {
    padding: 14px 18px; border-bottom: 1px solid #e5e7eb;
    display: flex; align-items: center; justify-content: space-between; gap: 10px;
}
.dir-picker-head h3 { margin: 0; font-size: 16px; }
.dir-picker-crumbs {
    padding: 10px 18px; background: #f8fafc; border-bottom: 1px solid #e5e7eb;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px;
    word-break: break-all; color: #334155;
}
.dir-picker-list {
    flex: 1 1 auto; overflow-y: auto; padding: 8px 0;
}
.dir-picker-item {
    display: flex; align-items: center; gap: 8px; padding: 8px 18px;
    cursor: pointer; border: 0; background: none; width: 100%; text-align: left;
    font: inherit; color: #1f2937;
}
.dir-picker-item:hover { background: #f1f5f9; }
.dir-picker-item .dir-icon { color: #2461c4; }
.dir-picker-item .dir-git-tag {
    font-size: 11px; color: #166534; background: #dcfce7;
    border-radius: 4px; padding: 1px 6px; margin-left: auto;
}
.dir-picker-empty { padding: 18px; color: #6b7280; font-style: italic; }
.dir-picker-error { padding: 18px; color: #b91c1c; }
.dir-picker-foot {
    padding: 12px 18px; border-top: 1px solid #e5e7eb;
    display: flex; gap: 8px; justify-content: flex-end; align-items: center;
}
.dir-picker-foot .spacer { flex: 1; }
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

        {{-- Three fields on one line. flex-basis is dropped from the
             default 240px so the row doesn't wrap at typical card widths;
             box-sizing is forced on the inputs/select inside this row so
             their rendered heights match exactly regardless of UA defaults. --}}
        <style>
            .row.tracker-basics .field { flex: 1 1 0; min-width: 160px; }
            .row.tracker-basics .field input,
            .row.tracker-basics .field select { width: 100%; height: 38px; box-sizing: border-box; }
        </style>
        <div class="row tracker-basics">
            <div class="field">
                <label>Name</label>
                <input type="text" name="name" value="{{ old('name', $project->name) }}" required>
            </div>
            <div class="field">
                <label>Tracker config</label>
                <select name="tracker_config_id" id="tracker_config_id" required>
                    <option value="">— choose —</option>
                    @foreach ($trackers as $t)
                        <option value="{{ $t->id }}" @selected(old('tracker_config_id', $project->tracker_config_id) == $t->id)>
                            {{ $t->name }} ({{ $t->type }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="field" style="position:relative;">
                <label style="display:flex; align-items:center; justify-content:space-between; gap:8px;">
                    <span>Tracker project key</span>
                    <a href="#" id="tpk-toggle" style="font-size:11px; font-weight:400; text-decoration:none;">Type manually</a>
                </label>
                @php($currentKey = old('tracker_project_key', $project->tracker_project_key))
                <select name="tracker_project_key" id="tpk-select" required data-current="{{ $currentKey }}">
                    @if ($currentKey)
                        <option value="{{ $currentKey }}" selected>{{ $currentKey }}</option>
                    @else
                        <option value="">— pick a tracker first —</option>
                    @endif
                </select>
                <input type="text" name="tracker_project_key" id="tpk-input"
                       value="{{ $currentKey }}" placeholder="KAN" autocomplete="off"
                       style="display:none;" disabled>
                <div class="help" id="tpk-help"
                     style="display:none; position:absolute; left:0; right:0; top:100%; font-size:12px; margin-top:2px;"></div>
            </div>
        </div>

        <script>
        (function () {
            const trackerSel = document.getElementById('tracker_config_id');
            const select     = document.getElementById('tpk-select');
            const input      = document.getElementById('tpk-input');
            const toggleLink = document.getElementById('tpk-toggle');
            const helpEl     = document.getElementById('tpk-help');
            if (!trackerSel || !select || !input || !toggleLink) return;

            // Laravel route binds tracker by id, so substitute at call time
            // rather than rendering N URLs.
            const urlTemplate = @json(route('admin.trackers.projects', ['tracker' => '__ID__']));

            function showError(msg) {
                if (!msg) {
                    helpEl.style.display = 'none';
                    helpEl.textContent = '';
                    return;
                }
                helpEl.style.display = '';
                helpEl.textContent = msg;
                helpEl.style.color = '#b91c1c';
            }

            // Reset the select to a single placeholder option. Keeps the
            // dropdown empty so the user gets a clean re-render whenever
            // the tracker changes.
            function resetSelect(placeholder) {
                select.innerHTML = '';
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = placeholder;
                select.appendChild(opt);
            }

            async function loadProjects() {
                const id = trackerSel.value;
                const desired = select.dataset.current || '';
                showError('');

                if (!id) {
                    resetSelect('— pick a tracker first —');
                    return;
                }

                resetSelect('Loading…');
                select.disabled = true;

                const url = urlTemplate.replace('__ID__', encodeURIComponent(id));
                try {
                    const res  = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                    const data = await res.json();
                    if (!res.ok) {
                        const status = data.http_status ? ' (HTTP ' + data.http_status + ')' : '';
                        showError('Couldn’t list projects' + status + ': ' + (data.error || 'unknown error') + '.');
                        resetSelect('— failed to load —');
                        if (desired) {
                            const opt = document.createElement('option');
                            opt.value = desired;
                            opt.textContent = desired + ' (current)';
                            opt.selected = true;
                            select.appendChild(opt);
                        }
                        select.disabled = false;
                        return;
                    }
                    const projects = Array.isArray(data.projects) ? data.projects : [];
                    if (projects.length === 0) {
                        showError('No projects returned by this tracker.');
                        resetSelect('— no projects —');
                        select.disabled = false;
                        return;
                    }

                    resetSelect('— choose —');
                    let matched = false;
                    for (const p of projects) {
                        const opt = document.createElement('option');
                        opt.value = p.key;
                        opt.textContent = p.name ? (p.name + ' (' + p.key + ')') : p.key;
                        if (p.key === desired) {
                            opt.selected = true;
                            matched = true;
                        }
                        select.appendChild(opt);
                    }
                    // Workspace no longer exposes the saved key — keep it
                    // selectable so the form still submits the prior value.
                    if (!matched && desired) {
                        const opt = document.createElement('option');
                        opt.value = desired;
                        opt.textContent = desired + ' (current, not in workspace)';
                        opt.selected = true;
                        select.appendChild(opt);
                    }
                    select.disabled = false;
                } catch (e) {
                    showError('Network error: ' + (e && e.message ? e.message : 'unknown') + '.');
                    resetSelect('— failed to load —');
                    select.disabled = false;
                }
            }

            trackerSel.addEventListener('change', function () {
                // Saved key probably isn't valid for the new workspace,
                // so clear "desired" to stop injecting a stale ghost option.
                select.dataset.current = '';
                input.value = '';
                if (manual) {
                    setManual(false);
                }
                loadProjects();
            });

            // Only one of {select, input} is active at a time. The other
            // gets `disabled` so it doesn't appear in form submission —
            // both share name="tracker_project_key" intentionally so the
            // controller code stays unchanged.
            let manual = false;
            function setManual(next) {
                manual = next;
                if (manual) {
                    select.style.display = 'none';
                    select.disabled = true;
                    input.style.display = '';
                    input.disabled = false;
                    input.required = true;
                    input.value = input.value || select.value || select.dataset.current || '';
                    toggleLink.textContent = 'Pick from list';
                    setTimeout(() => input.focus(), 0);
                } else {
                    input.style.display = 'none';
                    input.disabled = true;
                    input.required = false;
                    select.style.display = '';
                    select.disabled = false;
                    toggleLink.textContent = 'Type manually';
                }
            }

            toggleLink.addEventListener('click', function (e) {
                e.preventDefault();
                setManual(!manual);
            });

            loadProjects();
        })();
        </script>

        <div class="row">
            <div class="field full">
                <label>JQL template (optional)</label>
                <textarea name="jql_template" rows="3" style="min-height:80px;"
                          placeholder='project = {project} AND status = "To Do" AND (assignee in ({assignees}) OR labels in ({labels})) ORDER BY priority DESC, created ASC'>{{ old('jql_template', $project->jql_template) }}</textarea>
                <div class="help" style="line-height:1.55;">
                    Override the tracker's default. The following tokens are substituted at query time:
                    <ul style="margin:6px 0 4px 18px; padding:0;">
                        <li><code>{project}</code> — the <strong>Tracker project key</strong> on this project (e.g. <code>KAN</code>).</li>
                        <li><code>{assignees}</code> — quoted, comma-separated <code>accountId</code>s collected from each agent's identity on this tracker. Falls back to <code>currentUser()</code> when none are configured.</li>
                        <li><code>{labels}</code> — quoted, comma-separated unique <em>labels</em> from every agent on this project. Falls back to <code>"__ai_team_no_labels__"</code> (matches nothing) when empty.</li>
                    </ul>
                    Leave blank to use the tracker's <code>options.jql_template</code> or the built-in default shown above.
                </div>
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
    <div class="card-head">
        <h2 style="margin:0;">Working directories</h2>
        <button type="button" class="btn primary" id="paths-add-row">+ Add path</button>
    </div>

    @foreach ($project->paths as $p)
        <form id="path-del-{{ $p->id }}" method="POST" action="{{ route('admin.projects.paths.destroy', [$project, $p]) }}" onsubmit="return confirm('Remove path?');">
            @csrf @method('DELETE')
        </form>
    @endforeach

    <form method="POST" action="{{ route('admin.projects.paths.bulk-update', $project) }}" id="paths-bulk-form">
        @csrf @method('PUT')
        <table class="paths-table agents-bulk-table">
            <thead>
                <tr>
                    <th class="col-path">Path</th>
                    <th class="col-label">Label</th>
                    <th class="col-label">PR base branch</th>
                    <th class="col-default">Default</th>
                    <th class="col-actions"></th>
                </tr>
            </thead>
            <tbody id="paths-tbody">
            @foreach ($project->paths as $p)
                <tr>
                    <td>
                        <div class="path-input-group">
                            <input type="text" name="paths[{{ $p->id }}][path]" value="{{ $p->path }}" required data-path-input>
                            <button type="button" class="btn sm" data-dir-picker-open>Browse…</button>
                        </div>
                    </td>
                    <td><input type="text" name="paths[{{ $p->id }}][label]" value="{{ $p->label }}" placeholder="optional"></td>
                    <td><input type="text" name="paths[{{ $p->id }}][base_branch]" value="{{ $p->base_branch }}" placeholder="{{ $pathDefaultBranches[$p->id] ?? 'repo default' }}"></td>
                    <td class="col-default">
                        <input type="radio" name="default_key" value="{{ $p->id }}" @checked($p->is_default)>
                    </td>
                    <td class="actions">
                        <button form="path-del-{{ $p->id }}" type="submit" class="btn sm danger">Remove</button>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>

        <p id="paths-empty" style="color:#6b7280; @if ($project->paths->isNotEmpty()) display:none; @endif">No paths attached — click <em>+ Add path</em> to create one.</p>

        <div class="submit-row" style="margin-top:14px;">
            <button type="submit" class="btn primary">Save all changes</button>
            <span class="help" style="margin-left:10px;">Edits all paths, labels, and the default selection at once. New rows are created on save.</span>
        </div>
    </form>

    <template id="paths-new-row-template">
        <tr data-new-row>
            <td>
                <div class="path-input-group">
                    <input type="text" name="new_paths[__IDX__][path]" required placeholder="/abs/path/to/repo" data-path-input>
                    <button type="button" class="btn sm" data-dir-picker-open>Browse…</button>
                </div>
            </td>
            <td><input type="text" name="new_paths[__IDX__][label]" placeholder="optional"></td>
            <td><input type="text" name="new_paths[__IDX__][base_branch]" placeholder="repo default"></td>
            <td class="col-default">
                <input type="radio" name="default_key" value="new:__IDX__">
            </td>
            <td class="actions">
                <button type="button" class="btn sm danger" data-remove-new-row>Remove</button>
            </td>
        </tr>
    </template>

    <script>
    (function () {
        const addBtn = document.getElementById('paths-add-row');
        const tbody  = document.getElementById('paths-tbody');
        const tpl    = document.getElementById('paths-new-row-template');
        const empty  = document.getElementById('paths-empty');
        if (!addBtn || !tbody || !tpl) return;

        let counter = 0;

        addBtn.addEventListener('click', function () {
            const html = tpl.innerHTML.replace(/__IDX__/g, String(counter++));
            const wrap = document.createElement('tbody');
            wrap.innerHTML = html.trim();
            const row = wrap.firstElementChild;
            tbody.appendChild(row);
            if (empty) empty.style.display = 'none';
            const firstInput = row.querySelector('input[type="text"]');
            if (firstInput) firstInput.focus();
        });

        tbody.addEventListener('click', function (e) {
            const btn = e.target.closest('[data-remove-new-row]');
            if (!btn) return;
            const row = btn.closest('tr[data-new-row]');
            if (row) row.remove();
            if (empty && tbody.children.length === 0) empty.style.display = '';
        });
    })();
    </script>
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

{{-- ============= Directory picker modal ============= --}}
<div class="dir-picker-backdrop" id="dir-picker" role="dialog" aria-modal="true" aria-labelledby="dir-picker-title">
    <div class="dir-picker">
        <div class="dir-picker-head">
            <h3 id="dir-picker-title">Pick a working directory</h3>
            <button type="button" class="btn sm" data-dir-picker-close aria-label="Close">×</button>
        </div>
        <div class="dir-picker-crumbs" id="dir-picker-current">/</div>
        <div class="dir-picker-list" id="dir-picker-list"></div>
        <div class="dir-picker-foot">
            <button type="button" class="btn sm" id="dir-picker-up">Up</button>
            <span class="spacer"></span>
            <button type="button" class="btn" data-dir-picker-close>Cancel</button>
            <button type="button" class="btn primary" id="dir-picker-select">Select this folder</button>
        </div>
    </div>
</div>

<script>
(function () {
    const modal      = document.getElementById('dir-picker');
    if (!modal) return;
    const listEl     = document.getElementById('dir-picker-list');
    const currentEl  = document.getElementById('dir-picker-current');
    const upBtn      = document.getElementById('dir-picker-up');
    const selectBtn  = document.getElementById('dir-picker-select');
    const browseUrl  = @json(route('admin.filesystem.browse'));

    let activeInput  = null;
    let currentPath  = null;
    let parentPath   = null;
    let rootPath     = null;

    function open(targetInput) {
        activeInput = targetInput;
        modal.classList.add('open');
        const seed = (targetInput && targetInput.value && targetInput.value.trim()) || '';
        load(seed);
    }
    function close() {
        modal.classList.remove('open');
        activeInput = null;
    }

    async function load(path) {
        listEl.innerHTML = '<div class="dir-picker-empty">Loading…</div>';
        const url = browseUrl + (path ? ('?path=' + encodeURIComponent(path)) : '');
        try {
            const res = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            if (!res.ok) {
                const msg = res.status === 403
                    ? 'That path is outside the allowed filesystem root.'
                    : ('Browse failed: HTTP ' + res.status);
                listEl.innerHTML = '<div class="dir-picker-error">' + msg + '</div>';
                return;
            }
            const data = await res.json();
            currentPath = data.path;
            parentPath  = data.parent;
            rootPath    = data.root;
            currentEl.textContent = data.path;
            upBtn.disabled = !parentPath;
            renderEntries(data.entries || []);
        } catch (e) {
            listEl.innerHTML = '<div class="dir-picker-error">Browse failed: ' + (e && e.message ? e.message : 'network error') + '</div>';
        }
    }

    function renderEntries(entries) {
        if (entries.length === 0) {
            listEl.innerHTML = '<div class="dir-picker-empty">(no subdirectories)</div>';
            return;
        }
        listEl.innerHTML = '';
        for (const entry of entries) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'dir-picker-item';
            const icon = document.createElement('span');
            icon.className = 'dir-icon';
            icon.textContent = '📁';
            const name = document.createElement('span');
            name.textContent = entry.name;
            btn.appendChild(icon);
            btn.appendChild(name);
            if (entry.is_git) {
                const tag = document.createElement('span');
                tag.className = 'dir-git-tag';
                tag.textContent = 'git';
                btn.appendChild(tag);
            }
            btn.addEventListener('click', function () { load(entry.path); });
            listEl.appendChild(btn);
        }
    }

    upBtn.addEventListener('click', function () {
        if (parentPath) load(parentPath);
    });
    selectBtn.addEventListener('click', function () {
        if (activeInput && currentPath) {
            activeInput.value = currentPath;
            activeInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
        close();
    });
    modal.addEventListener('click', function (e) {
        if (e.target === modal || e.target.closest('[data-dir-picker-close]')) close();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('open')) close();
    });

    document.addEventListener('click', function (e) {
        const trigger = e.target.closest('[data-dir-picker-open]');
        if (!trigger) return;
        const group = trigger.closest('.path-input-group');
        const input = group ? group.querySelector('[data-path-input]') : null;
        if (input) open(input);
    });
})();
</script>

@endsection

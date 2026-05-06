@extends('layouts.admin')
@section('title', 'Project — ' . $project->name)
@section('content')
<div class="card">
    <div class="card-head">
        <h1 style="margin:0;">{{ $project->name }}</h1>
        <div>
            <a class="btn" href="{{ route('admin.projects.edit', $project) }}">Edit</a>
            <a class="btn" href="{{ route('admin.projects.index') }}">Back</a>
        </div>
    </div>
    <table>
        <tr><th>Tracker</th><td>{{ $project->trackerConfig?->name }} ({{ $project->trackerConfig?->type }})</td></tr>
        <tr><th>Project key</th><td><code>{{ $project->tracker_project_key }}</code></td></tr>
        <tr><th>Enabled</th><td>@if ($project->enabled)<span class="tag green">yes</span>@else<span class="tag gray">no</span>@endif</td></tr>
        <tr><th>JQL override</th><td><code>{{ $project->jql_template ?: '— (using tracker default)' }}</code></td></tr>
        <tr><th>Min priorities</th><td>{{ is_array($project->min_priorities) ? implode(', ', $project->min_priorities) : '—' }}</td></tr>
    </table>
</div>

<div class="card">
    <h2 style="margin-top:0;">Working directories</h2>
    <table>
        <thead><tr><th>Path</th><th>Label</th><th>Default</th><th></th></tr></thead>
        <tbody>
        @forelse ($project->paths as $p)
            <tr>
                <td><code>{{ $p->path }}</code></td>
                <td>{{ $p->label ?? '—' }}</td>
                <td>@if ($p->is_default)<span class="tag green">default</span>@endif</td>
                <td class="actions">
                    <form method="POST" action="{{ route('admin.projects.paths.destroy', [$project, $p]) }}" onsubmit="return confirm('Remove path?');">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">Remove</button>
                    </form>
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

<div class="card">
    <h2 style="margin-top:0;">Agents</h2>
    <table>
        <thead><tr><th>Name</th><th>Role</th><th>Driver</th><th></th></tr></thead>
        <tbody>
        @forelse ($project->agents as $a)
            <tr>
                <td><a href="{{ route('admin.agents.show', $a) }}">{{ $a->name }}</a></td>
                <td><span class="tag">{{ $a->role }}</span></td>
                <td>{{ $a->driver?->name ?? '(default)' }}</td>
                <td class="actions">
                    <form method="POST" action="{{ route('admin.projects.agents.destroy', [$project, $a]) }}" onsubmit="return confirm('Detach {{ $a->name }}?');">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">Detach</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="4" style="color:#6b7280;">No agents attached.</td></tr>
        @endforelse
        </tbody>
    </table>

    @if ($availableAgents->isNotEmpty())
        <form method="POST" action="{{ route('admin.projects.agents.store', $project) }}" style="margin-top:14px;">
            @csrf
            <div class="row">
                <div class="field">
                    <label>Attach agents</label>
                    <select name="agent_ids[]" multiple size="{{ min(8, max(4, $availableAgents->count())) }}" required>
                        @foreach ($availableAgents as $a)
                            <option value="{{ $a->id }}">{{ $a->name }} ({{ $a->role }})</option>
                        @endforeach
                    </select>
                    <div class="help">Hold ⌘ / Ctrl (or Shift for ranges) to select multiple, then click Attach.</div>
                </div>
                <div class="field" style="flex:0 0 auto; align-self:flex-end;">
                    <button type="submit" class="btn primary">Attach selected</button>
                </div>
            </div>
        </form>
    @else
        <p style="color:#6b7280;">All available agents are already attached.</p>
    @endif
</div>
@endsection

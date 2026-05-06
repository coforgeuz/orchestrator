@extends('layouts.admin')
@section('title', $project->exists ? 'Edit project' : 'New project')
@section('content')
<div class="card">
    <h1>{{ $project->exists ? 'Edit' : 'New' }} project</h1>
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
            <button type="submit" class="btn primary">Save</button>
            <a href="{{ route('admin.projects.index') }}" class="btn">Cancel</a>
        </div>
    </form>
</div>
@endsection

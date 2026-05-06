@extends('layouts.admin')
@section('title', $tracker->exists ? 'Edit tracker' : 'New tracker')
@section('content')
<div class="card">
    <h1>{{ $tracker->exists ? 'Edit' : 'New' }} tracker config</h1>
    <form method="POST" action="{{ $tracker->exists ? route('admin.trackers.update', $tracker) : route('admin.trackers.store') }}">
        @csrf
        @if ($tracker->exists) @method('PUT') @endif

        <div class="row">
            <div class="field">
                <label>Name</label>
                <input type="text" name="name" value="{{ old('name', $tracker->name) }}" required>
            </div>
            <div class="field">
                <label>Type</label>
                <select name="type">
                    <option value="jira" @selected(old('type', $tracker->type) === 'jira')>jira</option>
                </select>
            </div>
            <div class="field">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $tracker->enabled ?? true))> Enabled</label>
            </div>
        </div>

        <div class="row">
            <div class="field full">
                <label>Base URL</label>
                <input type="text" name="base_url" value="{{ old('base_url', $tracker->base_url) }}" placeholder="https://acme.atlassian.net">
            </div>
        </div>

        <div class="row">
            <div class="field">
                <label>Service email</label>
                <input type="email" name="email" value="{{ old('email', $tracker->email) }}">
            </div>
            <div class="field">
                <label>API token</label>
                <input type="password" name="api_token" value="{{ old('api_token', $tracker->api_token) }}" autocomplete="new-password">
                <div class="help">Stored encrypted at rest.</div>
            </div>
            <div class="field">
                <label>Service account ID</label>
                <input type="text" name="account_id" value="{{ old('account_id', $tracker->account_id) }}">
            </div>
        </div>

        <div class="row">
            <div class="field full">
                <label>Options (JSON)</label>
                <textarea name="options" rows="10" style="min-height:200px;">{{ old('options', is_array($tracker->options ?? null) ? json_encode($tracker->options, JSON_PRETTY_PRINT) : '') }}</textarea>
                <div class="help">Optional. Recognised keys for jira: <code>fields</code>, <code>jql_template</code>, <code>max_results</code>, <code>timeout</code>, <code>min_priorities</code>.</div>
            </div>
        </div>

        <div class="submit-row">
            <button type="submit" class="btn primary">Save</button>
            <a href="{{ route('admin.trackers.index') }}" class="btn">Cancel</a>
        </div>
    </form>
</div>
@endsection

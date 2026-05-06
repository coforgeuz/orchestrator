@extends('layouts.admin')
@section('title', $driver->exists ? 'Edit driver' : 'New driver')
@section('content')
<div class="card">
    <h1>{{ $driver->exists ? 'Edit' : 'New' }} driver</h1>
    <form method="POST" action="{{ $driver->exists ? route('admin.drivers.update', $driver) : route('admin.drivers.store') }}">
        @csrf
        @if ($driver->exists) @method('PUT') @endif

        <div class="row">
            <div class="field">
                <label>Name</label>
                <input type="text" name="name" value="{{ old('name', $driver->name) }}" required>
                <div class="help">Unique slug e.g. <code>claude-cli</code>, <code>claude-api</code>.</div>
            </div>
            <div class="field">
                <label>Transport</label>
                <select name="transport" id="transport" onchange="onTransportChange()">
                    @foreach (['cli', 'api'] as $t)
                        <option value="{{ $t }}" @selected(old('transport', $driver->transport) === $t)>{{ $t }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label>Timeout (s)</label>
                <input type="number" name="timeout" value="{{ old('timeout', $driver->timeout ?? 600) }}" min="1" required>
            </div>
        </div>

        <div class="row api-fields">
            <div class="field">
                <label>Provider <span class="help">(api transport)</span></label>
                <input type="text" name="provider" value="{{ old('provider', $driver->provider) }}" placeholder="anthropic|gemini|...">
            </div>
            <div class="field">
                <label>Model</label>
                <input type="text" name="model" value="{{ old('model', $driver->model) }}" placeholder="claude-opus-4-7">
            </div>
            <div class="field full">
                <label>API key</label>
                <input type="password" name="api_key" value="{{ old('api_key', $driver->api_key) }}" autocomplete="new-password">
                <div class="help">Stored encrypted at rest.</div>
            </div>
        </div>

        <div class="row cli-fields">
            <div class="field">
                <label>Binary <span class="help">(cli transport)</span></label>
                <input type="text" name="binary" value="{{ old('binary', $driver->binary) }}" placeholder="claude">
                <div class="help">Leave empty to use the <code>claude</code> binary found on the system <code>PATH</code>.</div>
            </div>
            <div class="field full">
                <label>Args (one per line)</label>
                <textarea name="args" rows="4" style="min-height:80px;">{{ old('args', is_array($driver->args ?? null) ? implode("\n", $driver->args) : '') }}</textarea>
                <div class="help">e.g. <code>--dangerously-skip-permissions</code> on its own line, <code>-p</code> on the next.</div>
            </div>
        </div>

        <div class="row">
            <div class="field">
                <label><input type="checkbox" name="is_default" value="1" @checked(old('is_default', $driver->is_default))> Default driver</label>
                <div class="help">Used when an agent has no explicit driver.</div>
            </div>
            <div class="field">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $driver->enabled ?? true))> Enabled</label>
            </div>
        </div>

        <div class="submit-row">
            <button type="submit" class="btn primary">Save</button>
            <a href="{{ route('admin.drivers.index') }}" class="btn">Cancel</a>
        </div>
    </form>
</div>

<script>
function onTransportChange() {
    var t = document.getElementById('transport').value;
    document.querySelectorAll('.api-fields').forEach(el => el.style.display = (t === 'api' ? 'flex' : 'none'));
    document.querySelectorAll('.cli-fields').forEach(el => el.style.display = (t === 'cli' ? 'flex' : 'none'));
}
onTransportChange();
</script>
@endsection

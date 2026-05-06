@extends('layouts.admin')
@section('title', 'Agent — ' . $agent->name)
@section('content')
<div class="card">
    <div class="card-head">
        <h1 style="margin:0;">{{ $agent->name }}</h1>
        <div>
            <a class="btn" href="{{ route('admin.agents.edit', $agent) }}">Edit</a>
            <a class="btn" href="{{ route('admin.agents.index') }}">Back</a>
        </div>
    </div>
    <table>
        <tr><th>Role</th><td><span class="tag">{{ $agent->role }}</span></td></tr>
        <tr><th>Driver</th><td>{{ $agent->driver?->name ?? '(default)' }}</td></tr>
        @if ($agent->class_override)
            <tr><th>Class override</th><td><code>{{ $agent->class_override }}</code></td></tr>
        @endif
        <tr><th>Enabled</th><td>@if ($agent->enabled)<span class="tag green">yes</span>@else<span class="tag gray">no</span>@endif</td></tr>
        <tr><th>Projects</th><td>
            @forelse ($agent->projects as $p)
                <a href="{{ route('admin.projects.show', $p) }}">{{ $p->name }}</a>@if (! $loop->last), @endif
            @empty — @endforelse
        </td></tr>
    </table>
</div>

<div class="card">
    <h2 style="margin-top:0;">Skill</h2>
    <pre style="white-space:pre-wrap; font-family:ui-monospace,SFMono-Regular,Menlo,monospace; background:#fafbfc; padding:12px; border-radius:6px; max-height:400px; overflow:auto;">{{ $agent->skill }}</pre>
</div>

<div class="card">
    <h2 style="margin-top:0;">Tracker identities</h2>

    @foreach ($agent->identities as $i)
        <form id="ident-{{ $i->id }}" method="POST" action="{{ route('admin.agents.identities.update', [$agent, $i]) }}">
            @csrf @method('PUT')
        </form>
        <form id="ident-del-{{ $i->id }}" method="POST" action="{{ route('admin.agents.identities.destroy', [$agent, $i]) }}" onsubmit="return confirm('Remove identity?');">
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

    @if ($trackers->isNotEmpty())
        <form method="POST" action="{{ route('admin.agents.identities.store', $agent) }}" style="margin-top:14px;">
            @csrf
            <h3 style="font-size:14px; margin:0 0 8px;">Add identity</h3>
            <div class="row">
                <div class="field">
                    <label>Tracker</label>
                    <select name="tracker_config_id" required>
                        <option value="">— choose —</option>
                        @foreach ($trackers as $t)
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
</div>
@endsection

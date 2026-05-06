@extends('layouts.admin')
@section('title', 'Agents')
@section('content')
<div class="card">
    <div class="card-head">
        <h1 style="margin:0;">Agents</h1>
        <div>
            <form method="POST" action="{{ route('admin.agents.seed-defaults') }}" style="display:inline;"
                  onsubmit="return confirm('Create the bundled default agents (pm, backend, frontend, qa, security)? Existing agents are left alone.');">
                @csrf
                <button type="submit" class="btn">Create default agents</button>
            </form>
            <a class="btn primary" href="{{ route('admin.agents.create') }}">New agent</a>
        </div>
    </div>
    <table>
        <thead><tr><th>Name</th><th>Role</th><th>Driver</th><th>Class override</th><th>Enabled</th><th></th></tr></thead>
        <tbody>
        @forelse ($agents as $a)
            <tr>
                <td><a href="{{ route('admin.agents.show', $a) }}">{{ $a->name }}</a></td>
                <td><span class="tag">{{ $a->role }}</span></td>
                <td>{{ $a->driver?->name ?? '(default)' }}</td>
                <td>{{ $a->class_override ? class_basename($a->class_override) : '—' }}</td>
                <td>@if ($a->enabled)<span class="tag green">yes</span>@else<span class="tag gray">no</span>@endif</td>
                <td class="actions">
                    <a class="btn sm" href="{{ route('admin.agents.edit', $a) }}">Edit</a>
                    <form method="POST" action="{{ route('admin.agents.destroy', $a) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $a->name }}?');">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">Delete</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" style="color:#6b7280;">No agents yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection

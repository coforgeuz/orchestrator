@extends('layouts.admin')
@section('title', 'Projects')
@section('content')
<div class="card">
    <div class="card-head">
        <h1 style="margin:0;">Projects</h1>
        <a class="btn primary" href="{{ route('admin.projects.create') }}">New project</a>
    </div>
    <table>
        <thead><tr><th>Name</th><th>Tracker</th><th>Key</th><th>Paths</th><th>Agents</th><th>Enabled</th><th></th></tr></thead>
        <tbody>
        @forelse ($projects as $p)
            <tr>
                <td><a href="{{ route('admin.projects.edit', $p) }}">{{ $p->name }}</a></td>
                <td>{{ $p->trackerConfig?->name }}</td>
                <td>{{ $p->tracker_project_key }}</td>
                <td>{{ $p->paths->count() }}</td>
                <td>{{ $p->agents->unique('id')->count() }}</td>
                <td>@if ($p->enabled)<span class="tag green">yes</span>@else<span class="tag gray">no</span>@endif</td>
                <td class="actions">
                    <a class="btn sm" href="{{ route('admin.projects.edit', $p) }}">Edit</a>
                    <form method="POST" action="{{ route('admin.projects.destroy', $p) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $p->name }}?');">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">Delete</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="7" style="color:#6b7280;">No projects yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection

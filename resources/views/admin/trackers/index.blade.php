@extends('layouts.admin')
@section('title', 'Tracker configs')
@section('content')
<div class="card">
    <div class="card-head">
        <h1 style="margin:0;">Tracker configs</h1>
        <a class="btn primary" href="{{ route('admin.trackers.create') }}">New tracker</a>
    </div>
    <table>
        <thead><tr><th>Name</th><th>Type</th><th>Base URL</th><th>Email</th><th>Enabled</th><th></th></tr></thead>
        <tbody>
        @forelse ($trackers as $t)
            <tr>
                <td>{{ $t->name }}</td>
                <td><span class="tag">{{ $t->type }}</span></td>
                <td>{{ $t->base_url }}</td>
                <td>{{ $t->email }}</td>
                <td>@if ($t->enabled)<span class="tag green">yes</span>@else<span class="tag gray">no</span>@endif</td>
                <td class="actions">
                    <a class="btn sm" href="{{ route('admin.trackers.edit', $t) }}">Edit</a>
                    <form method="POST" action="{{ route('admin.trackers.destroy', $t) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $t->name }}?');">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">Delete</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" style="color:#6b7280;">No tracker configs yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection

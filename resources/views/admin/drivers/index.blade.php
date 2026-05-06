@extends('layouts.admin')
@section('title', 'AI drivers')
@section('content')
    <div class="card">
        <div class="card-head">
            <h1 style="margin:0;">AI drivers</h1>
            <a class="btn primary" href="{{ route('admin.drivers.create') }}">New driver</a>
        </div>
        <table>
            <thead><tr>
                <th>Name</th><th>Transport</th><th>Provider/Binary</th><th>Model</th>
                <th>Default</th><th>Enabled</th><th></th>
            </tr></thead>
            <tbody>
            @forelse ($drivers as $d)
                <tr>
                    <td>{{ $d->name }}</td>
                    <td><span class="tag">{{ $d->transport }}</span></td>
                    <td>{{ $d->provider ?? $d->binary }}</td>
                    <td>{{ $d->model ?? '—' }}</td>
                    <td>@if ($d->is_default)<span class="tag green">default</span>@endif</td>
                    <td>@if ($d->enabled)<span class="tag green">yes</span>@else<span class="tag gray">no</span>@endif</td>
                    <td class="actions">
                        <a class="btn sm" href="{{ route('admin.drivers.edit', $d) }}">Edit</a>
                        <form method="POST" action="{{ route('admin.drivers.destroy', $d) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $d->name }}?');">
                            @csrf @method('DELETE')
                            <button class="btn sm danger">Delete</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" style="color:#6b7280;">No drivers yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection

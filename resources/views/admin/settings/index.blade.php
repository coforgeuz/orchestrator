@extends('layouts.admin')
@section('title', 'Settings')
@section('content')
    <div class="card">
        <div class="card-head">
            <h1 style="margin:0;">Settings</h1>
            <a class="btn primary" href="{{ route('admin.settings.create') }}">New setting</a>
        </div>
        <table>
            <thead><tr><th>Key</th><th>Value</th><th></th></tr></thead>
            <tbody>
            @forelse ($settings as $s)
                <tr>
                    <td><code>{{ $s->key }}</code></td>
                    <td style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;">{{ $s->value }}</td>
                    <td class="actions">
                        <a class="btn sm" href="{{ route('admin.settings.edit', $s) }}">Edit</a>
                        <form method="POST" action="{{ route('admin.settings.destroy', $s) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $s->key }}?');">
                            @csrf @method('DELETE')
                            <button class="btn sm danger" type="submit">Delete</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="3" style="color:#6b7280;">No settings yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection

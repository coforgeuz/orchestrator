@extends('layouts.admin')
@section('title', 'Integrations')
@section('content')
    <div class="card">
        <div class="card-head">
            <h1 style="margin:0;">Integrations</h1>
            <a class="btn primary" href="{{ route('admin.integrations.create') }}">New integration</a>
        </div>
        <table>
            <thead><tr>
                <th>Provider</th><th>Mode</th><th>Label</th><th>Status</th>
                <th>Last used</th><th></th>
            </tr></thead>
            <tbody>
            @forelse ($integrations as $i)
                <tr>
                    <td><span class="tag">{{ $i->provider }}</span></td>
                    <td>{{ $i->mode === 'api_token' ? 'API token' : 'Subscription' }}</td>
                    <td>{{ $i->label ?? '—' }}</td>
                    <td>
                        @if ($i->status === 'authorized')
                            <span class="tag green">authorized</span>
                        @elseif ($i->status === 'failed')
                            <span class="tag" style="background:#fee2e2;color:#991b1b;">failed</span>
                        @else
                            <span class="tag gray">{{ $i->status }}</span>
                        @endif
                    </td>
                    <td>{{ $i->last_used_at?->diffForHumans() ?? '—' }}</td>
                    <td class="actions">
                        <a class="btn sm" href="{{ route('admin.integrations.show', $i) }}">View</a>
                        <form method="POST" action="{{ route('admin.integrations.destroy', $i) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $i->label ?? 'integration #'.$i->id }}?');">
                            @csrf @method('DELETE')
                            <button class="btn sm danger">Delete</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" style="color:#6b7280;">No integrations yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection

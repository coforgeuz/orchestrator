@extends('layouts.admin')
@section('title', 'Integration')
@section('content')
    <div class="card">
        <div class="card-head">
            <h1 style="margin:0;">Integration #{{ $integration->id }}</h1>
            <a class="btn" href="{{ route('admin.integrations.index') }}">Back</a>
        </div>
        @php
            $token = (string) ($integration->token ?? '');
            $masked = $token === '' ? '—' : str_repeat('•', max(0, min(20, strlen($token) - 4))).substr($token, -4);
        @endphp
        <dl style="display:grid;grid-template-columns:160px 1fr;gap:8px 16px;">
            <dt>Provider</dt><dd>{{ $integration->provider }}</dd>
            <dt>Mode</dt><dd>{{ $integration->mode }}</dd>
            <dt>Label</dt><dd>{{ $integration->label ?? '—' }}</dd>
            <dt>Status</dt><dd>{{ $integration->status }}</dd>
            <dt>Token</dt><dd><code>{{ $masked }}</code></dd>
            <dt>OAuth session</dt><dd>{{ $integration->oauth_session_id ?? '—' }}</dd>
            <dt>Last used</dt><dd>{{ $integration->last_used_at?->toDateTimeString() ?? '—' }}</dd>
            <dt>Created</dt><dd>{{ $integration->created_at?->toDateTimeString() }}</dd>
            <dt>Meta</dt><dd><pre style="white-space:pre-wrap;">{{ json_encode($integration->meta, JSON_PRETTY_PRINT) }}</pre></dd>
        </dl>
        <div class="submit-row">
            <form method="POST" action="{{ route('admin.integrations.destroy', $integration) }}" onsubmit="return confirm('Delete this integration?');">
                @csrf @method('DELETE')
                <button class="btn danger">Delete</button>
            </form>
        </div>
    </div>
@endsection

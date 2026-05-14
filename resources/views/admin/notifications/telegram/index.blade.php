@extends('layouts.admin')
@section('title', 'Notifications · Telegram')
@section('content')

<div class="card">
    <div class="card-head">
        <h1 style="margin:0;">Telegram notifications</h1>
        @if ($enabled)
            <span class="tag green">enabled</span>
        @else
            <span class="tag gray">disabled</span>
        @endif
    </div>

    <form method="POST" action="{{ route('admin.notifications.telegram.update') }}">
        @csrf
        @method('PUT')

        <div class="row">
            <div class="field">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $enabled))> Master switch (enable Telegram notifications)</label>
            </div>
        </div>

        <div class="row">
            <div class="field full">
                <label>Bot token</label>
                <input type="password" name="bot_token" value=""
                       autocomplete="new-password"
                       placeholder="{{ $hasBotToken ? 'leave blank to keep existing' : 'paste BotFather token' }}">
                <div class="help">Stored in <code>ai_settings.telegram_bot_token</code>. Leave blank on save to preserve the current value.</div>
            </div>
        </div>

        <div class="row">
            <div class="field">
                <label>Bot username</label>
                <input type="text" value="{{ $botUsername !== '' ? '@'.$botUsername : '(unknown — saving with a valid token will populate)' }}" disabled>
            </div>
            <div class="field">
                <label>Webhook secret</label>
                <input type="text" value="{{ $hasWebhookSecret ? 'set (hidden)' : 'unset — will be auto-generated on save' }}" disabled>
            </div>
        </div>

        <div class="row">
            <div class="field">
                <label><input type="checkbox" name="notify_completed" value="1" @checked(old('notify_completed', $notifyCompleted))> Notify on run completed</label>
            </div>
            <div class="field">
                <label><input type="checkbox" name="notify_failed" value="1" @checked(old('notify_failed', $notifyFailed))> Notify on run failed</label>
            </div>
            <div class="field">
                <label><input type="checkbox" name="notify_paused" value="1" @checked(old('notify_paused', $notifyPaused))> Notify on run paused</label>
            </div>
        </div>

        <div class="submit-row">
            <button type="submit" class="btn primary">Save settings</button>
        </div>
    </form>
</div>

<div class="card">
    <div class="card-head">
        <h2 style="margin:0;">Webhook</h2>
    </div>

    <div class="row">
        <div class="field full">
            <form method="POST" action="{{ route('admin.notifications.telegram.webhook.set') }}">
                @csrf
                <label>Webhook URL</label>
                <input type="url" name="webhook_url" placeholder="https://your-host/telegram/webhook/<secret>" required>
                <div class="help">The URL Telegram will POST updates to. The path's <code>&lt;secret&gt;</code> must match the stored webhook secret.</div>
                <div class="submit-row" style="margin-top:10px;">
                    <button type="submit" class="btn primary">Set webhook</button>
                </div>
            </form>
        </div>
    </div>

    <div class="row">
        <div class="field full">
            <form method="POST" action="{{ route('admin.notifications.telegram.webhook.delete') }}"
                  onsubmit="return confirm('Clear the Telegram webhook?');">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn danger">Delete webhook</button>
                <span class="help" style="margin-left:8px;">Tells Telegram to stop POSTing updates to us.</span>
            </form>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2 style="margin:0;">Auth tokens</h2>
    </div>

    <table>
        <thead>
            <tr>
                <th>Label</th>
                <th>Token</th>
                <th>Expires</th>
                <th>Deep link</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        @forelse ($tokens as $token)
            <tr>
                <td>{{ $token->label ?: '—' }}</td>
                <td><code>{{ mb_substr($token->token, 0, 8) }}…</code></td>
                <td>{{ $token->expires_at?->toDateTimeString() ?? 'never' }}</td>
                <td>
                    @if ($token->deep_link)
                        <a href="{{ $token->deep_link }}" target="_blank" rel="noopener">{{ $token->deep_link }}</a>
                    @else
                        <span class="tag gray">bot username unknown</span>
                    @endif
                </td>
                <td class="actions">
                    <form method="POST" action="{{ route('admin.notifications.telegram.tokens.destroy', $token) }}"
                          style="display:inline;" onsubmit="return confirm('Revoke this token?');">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">Revoke</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="5" style="color:#6b7280;">No active auth tokens.</td></tr>
        @endforelse
        </tbody>
    </table>

    <form method="POST" action="{{ route('admin.notifications.telegram.tokens.store') }}" style="margin-top:14px;">
        @csrf
        <div class="row">
            <div class="field">
                <label>Label</label>
                <input type="text" name="label" maxlength="120" placeholder="e.g. Alice (PM)">
            </div>
            <div class="field">
                <label>TTL (hours)</label>
                <input type="number" name="ttl_hours" min="1" max="720" value="24">
            </div>
            <div class="field">
                <label>&nbsp;</label>
                <button type="submit" class="btn primary">Generate token</button>
            </div>
        </div>
    </form>
</div>

<div class="card">
    <div class="card-head">
        <h2 style="margin:0;">Recipients</h2>
    </div>

    <table>
        <thead>
            <tr>
                <th>Chat ID</th>
                <th>Display name</th>
                <th>Username</th>
                <th>Authorized</th>
                <th>Enabled</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        @forelse ($recipients as $recipient)
            <tr>
                <td><code>{{ $recipient->chat_id }}</code></td>
                <td>{{ $recipient->display_name ?: '—' }}</td>
                <td>{{ $recipient->username ? '@'.$recipient->username : '—' }}</td>
                <td>{{ $recipient->authorized_at?->toDateTimeString() ?? '—' }}</td>
                <td>@if ($recipient->enabled)<span class="tag green">yes</span>@else<span class="tag gray">no</span>@endif</td>
                <td class="actions">
                    <form method="POST" action="{{ route('admin.notifications.telegram.recipients.update', $recipient) }}" style="display:inline;">
                        @csrf @method('PUT')
                        <input type="hidden" name="enabled" value="{{ $recipient->enabled ? '0' : '1' }}">
                        <button class="btn sm">{{ $recipient->enabled ? 'Disable' : 'Enable' }}</button>
                    </form>
                    <form method="POST" action="{{ route('admin.notifications.telegram.recipients.destroy', $recipient) }}" style="display:inline;" onsubmit="return confirm('Remove recipient {{ $recipient->chat_id }}?');">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">Remove</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" style="color:#6b7280;">No recipients registered yet. Hand out an auth-token deep link above.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="card">
    <div class="card-head">
        <h2 style="margin:0;">Test broadcast</h2>
    </div>
    <p style="margin:0 0 10px;">Send a single smoke-test message to every enabled recipient.</p>
    <form method="POST" action="{{ route('admin.notifications.telegram.test') }}">
        @csrf
        <button type="submit" class="btn primary">Send test message</button>
    </form>
</div>

@endsection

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

    @if (! $botConfigured)
        <div class="row">
            <div class="field full">
                <div class="help" style="color:#b45309;">
                    <strong>TELEGRAM_BOT_TOKEN is not set in .env.</strong>
                    Set it and reload — without it, outbound notifications and bot commands will fail.
                </div>
            </div>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.notifications.telegram.update') }}">
        @csrf
        @method('PUT')
        <div class="row">
            <div class="field">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $enabled))> Enable Telegram notifications</label>
                <div class="help">When enabled, all run events (completed, failed, paused) fan out to every joined recipient. Disabling stops sends and webhook ingress.</div>
            </div>
        </div>
        <div class="submit-row">
            <button type="submit" class="btn primary">Save</button>
        </div>
    </form>
</div>

@if ($enabled)
<div class="card">
    <div class="card-head">
        <h2 style="margin:0;">Join command</h2>
        <form method="POST" action="{{ route('admin.notifications.telegram.rotate-token') }}"
              onsubmit="return confirm('Revoke the current token and issue a new one?');">
            @csrf
            <button type="submit" class="btn sm">Rotate token</button>
        </form>
    </div>

    @if ($joinCommand)
        <p style="margin:0 0 10px;">
            Share this command — anyone who sends it to <strong>{{ $botUsername ? '@'.$botUsername : 'the bot' }}</strong> will start receiving notifications for every project's runs.
        </p>
        <div class="row">
            <div class="field full">
                <input type="text" value="{{ $joinCommand }}" readonly onclick="this.select();"
                       style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:14px;">
            </div>
        </div>
        @if ($deepLink)
            <div class="row">
                <div class="field full">
                    <label>One-click deep link</label>
                    <a href="{{ $deepLink }}" target="_blank" rel="noopener">{{ $deepLink }}</a>
                    <div class="help">Opening this link in a Telegram client pre-fills <code>{{ $joinCommand }}</code>.</div>
                </div>
            </div>
        @endif
        <div class="help" style="margin-top:8px;">
            Token expires {{ $token->expires_at?->toDateTimeString() ?? 'never' }}. Rotate it to invalidate previous distributions without disabling the integration.
        </div>
    @else
        <p style="color:#6b7280;">No active token. Save the form above with the enable box ticked to mint one.</p>
    @endif
</div>
@endif

<div class="card">
    <div class="card-head">
        <h2 style="margin:0;">Webhook</h2>
        <span class="help">{{ $hasWebhookSecret ? 'secret: set' : 'secret: unset — enabling notifications will generate one' }}</span>
    </div>

    <div class="row">
        <div class="field full">
            <form method="POST" action="{{ route('admin.notifications.telegram.webhook.set') }}">
                @csrf
                <label>Webhook URL</label>
                <input type="url" name="webhook_url" placeholder="https://your-host/telegram/webhook/<secret>" required>
                <div class="help">The URL Telegram will POST updates to. The path's <code>&lt;secret&gt;</code> must match the stored webhook secret. The same call also publishes <code>/join</code> to the bot's command menu.</div>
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
            <tr><td colspan="6" style="color:#6b7280;">No recipients yet. Share the /join command above.</td></tr>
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

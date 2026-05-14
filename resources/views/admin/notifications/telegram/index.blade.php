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
                    Set it and reload — without it, outbound notifications and the join link will not work.
                </div>
            </div>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.notifications.telegram.update') }}">
        @csrf
        @method('PUT')
        <div class="row">
            <div class="field">
                <label>
                    <input type="checkbox" name="enabled" value="1" id="telegram-enable-checkbox" @checked(old('enabled', $enabled))>
                    Enable Telegram notifications
                </label>
                <div class="help">When enabled, every run event (completed, failed, paused) is fanned out to anyone who joined via the invite link below. Disabling stops sends.</div>
            </div>
        </div>

        @if ($deepLink)
            <div class="row" id="telegram-deep-link-row" style="display:none;">
                <div class="field full">
                    <label>Invite link — copy before clicking Save</label>
                    <p style="margin:0 0 8px;">
                        Open this link in Telegram to register as a notification recipient. After you click Save the link is no longer shown on this page; copy it now or share it with anyone who should receive notifications.
                    </p>
                    <a href="{{ $deepLink }}" target="_blank" rel="noopener"
                       style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:14px; word-break:break-all;">
                        {{ $deepLink }}
                    </a>
                </div>
            </div>
        @endif

        <div class="submit-row">
            <button type="submit" class="btn primary">Save</button>
        </div>
    </form>
</div>

@if ($deepLink)
<script>
(function () {
    const checkbox = document.getElementById('telegram-enable-checkbox');
    const row = document.getElementById('telegram-deep-link-row');
    if (!checkbox || !row) return;

    const sync = () => { row.style.display = checkbox.checked ? '' : 'none'; };
    checkbox.addEventListener('change', sync);
    sync();
})();
</script>
@endif

@endsection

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

    @if (session('deep_link'))
        <div class="row">
            <div class="field full">
                <label>Invite link</label>
                <p style="margin:0 0 8px;">Open this link in Telegram to register yourself as a notification recipient. This link is only shown once — copy it now if you need to share it.</p>
                <a href="{{ session('deep_link') }}" target="_blank" rel="noopener"
                   style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:14px; word-break:break-all;">
                    {{ session('deep_link') }}
                </a>
            </div>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.notifications.telegram.update') }}">
        @csrf
        @method('PUT')
        <div class="row">
            <div class="field">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $enabled))> Enable Telegram notifications</label>
                <div class="help">When enabled, every run event (completed, failed, paused) is fanned out to anyone who joined via the invite link. Disabling stops sends.</div>
            </div>
        </div>
        <div class="submit-row">
            <button type="submit" class="btn primary">Save</button>
        </div>
    </form>
</div>

@endsection

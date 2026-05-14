<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\Run;
use App\Models\TelegramRecipient;
use App\Models\TrackerConfig;
use App\Support\Settings;
use App\Telegram\TelegramNotifier;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Settings::flush();
    Settings::set('telegram_enabled', true);
    Settings::set('telegram_bot_token', 'fake-token');
    Settings::set('telegram_notify_completed', true);
    Settings::set('telegram_notify_failed', true);
    Settings::set('telegram_notify_paused', true);

    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
    ]);
});

function makeRun(): Run
{
    $tracker = TrackerConfig::create([
        'name' => 'tracker-'.uniqid(),
        'type' => 'jira',
        'enabled' => true,
    ]);
    $project = Project::create([
        'name' => 'proj-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'KAN',
        'enabled' => true,
    ]);

    return Run::create([
        'issue_key' => 'KAN-42',
        'project_id' => $project->id,
        'status' => Run::STATUS_RUNNING,
    ]);
}

it('sends one message per enabled recipient on notifyRunCompleted', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);
    TelegramRecipient::create(['chat_id' => 2, 'enabled' => true, 'authorized_at' => now()]);
    TelegramRecipient::create(['chat_id' => 3, 'enabled' => false, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun());

    Http::assertSentCount(2);
});

it('is a no-op when the master switch is off', function (): void {
    Settings::set('telegram_enabled', false);
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun());

    Http::assertNothingSent();
});

it('is a no-op when telegram_notify_completed is off', function (): void {
    Settings::set('telegram_notify_completed', false);
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun());

    Http::assertNothingSent();
});

it('is a no-op when telegram_notify_failed is off', function (): void {
    Settings::set('telegram_notify_failed', false);
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunFailed(makeRun(), null, 'because');

    Http::assertNothingSent();
});

it('is a no-op when telegram_notify_paused is off', function (): void {
    Settings::set('telegram_notify_paused', false);
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunPaused(makeRun(), 'backend', 'why');

    Http::assertNothingSent();
});

it('swallows transport errors and logs them without throwing', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'boom'], 500),
    ]);

    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);
    TelegramRecipient::create(['chat_id' => 2, 'enabled' => true, 'authorized_at' => now()]);

    // Must not throw despite every send failing.
    app(TelegramNotifier::class)->notifyRunCompleted(makeRun());

    Http::assertSentCount(2);
});

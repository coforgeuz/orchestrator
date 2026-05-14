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

it('includes PR URLs in completed notifications', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun(), [
        '/repo/backend' => 'https://github.com/acme/backend/pull/42',
        '/repo/frontend' => 'https://github.com/acme/frontend/pull/9',
    ]);

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return str_contains($text, 'PRs:')
            && str_contains($text, 'https://github.com/acme/backend/pull/42')
            && str_contains($text, 'https://github.com/acme/frontend/pull/9');
    });
});

it('renders a single PR as a single line in completed notifications', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun(), [
        '/repo/backend' => 'https://github.com/acme/backend/pull/7',
    ]);

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return str_contains($text, 'PR: https://github.com/acme/backend/pull/7')
            && ! str_contains($text, 'PRs:');
    });
});

it('omits the PR section when no PRs are present', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun());

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return ! str_contains($text, 'PR:') && ! str_contains($text, 'PRs:');
    });
});

it('includes PR URLs in failed notifications when partial PRs were opened', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunFailed(makeRun(), null, 'oops', [
        '/repo/backend' => 'https://github.com/acme/backend/pull/12',
    ]);

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return str_contains($text, 'PR: https://github.com/acme/backend/pull/12');
    });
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

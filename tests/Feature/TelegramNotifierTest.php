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
    config()->set('services.telegram.bot_token', 'fake-token');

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

it('includes PR URLs in completed notifications', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun(), [
        '/repo/backend' => 'https://github.com/acme/backend/pull/42',
        '/repo/frontend' => 'https://github.com/acme/frontend/pull/9',
    ]);

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return str_contains($text, '<b>PRs:</b>')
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

        return str_contains($text, '<b>PR:</b>')
            && str_contains($text, 'href="https://github.com/acme/backend/pull/7"')
            && ! str_contains($text, '<b>PRs:</b>');
    });
});

it('omits the PR section when no PRs are present', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunCompleted(makeRun());

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return ! str_contains($text, '<b>PR:</b>') && ! str_contains($text, '<b>PRs:</b>');
    });
});

it('includes PR URLs in failed notifications when partial PRs were opened', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    app(TelegramNotifier::class)->notifyRunFailed(makeRun(), null, 'oops', [
        '/repo/backend' => 'https://github.com/acme/backend/pull/12',
    ]);

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return str_contains($text, '<b>PR:</b>')
            && str_contains($text, 'href="https://github.com/acme/backend/pull/12"');
    });
});

it('includes title, description, and duration in notifications', function (): void {
    TelegramRecipient::create(['chat_id' => 1, 'enabled' => true, 'authorized_at' => now()]);

    $tracker = TrackerConfig::create(['name' => 'tracker-x', 'type' => 'jira', 'enabled' => true]);
    $project = Project::create([
        'name' => 'proj-x',
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'KAN',
        'enabled' => true,
    ]);
    $run = Run::create([
        'issue_key' => 'KAN-99',
        'project_id' => $project->id,
        'status' => Run::STATUS_COMPLETED,
        'issue_payload' => [
            'title' => 'Wire up the login form',
            'description' => 'Add validation and a submit handler.',
        ],
    ]);
    // Force a measurable run window.
    $run->created_at = now()->subMinutes(3)->subSeconds(15);
    $run->updated_at = now();
    $run->save();

    app(TelegramNotifier::class)->notifyRunCompleted($run);

    Http::assertSent(function ($r): bool {
        $text = (string) ($r['text'] ?? '');

        return str_contains($text, '<b>Title:</b> Wire up the login form')
            && str_contains($text, '<b>Description:</b>')
            && str_contains($text, 'Add validation and a submit handler.')
            && preg_match('/<b>Duration:<\/b> 3m \d+s/', $text) === 1;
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

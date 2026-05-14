<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
use App\Models\TrackerConfig;
use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    Settings::flush();
    Settings::set('telegram_enabled', true);
    config()->set('services.telegram.bot_token', 'fake-token');
    Settings::set('telegram_webhook_secret', 'topsecret');
    // Fake outbound Telegram API so getMe / sendMessage replies succeed.
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
    ]);
});

function postUpdate(array $payload, string $pathSecret, ?string $headerSecret = null): TestResponse
{
    return test()->withHeaders([
        'X-Telegram-Bot-Api-Secret-Token' => $headerSecret ?? $pathSecret,
    ])->postJson('/telegram/webhook/'.$pathSecret, $payload);
}

it('returns 404 when the path secret does not match', function (): void {
    postUpdate(
        ['message' => ['chat' => ['id' => 1], 'text' => '/start abc']],
        'wrong-secret',
    )->assertStatus(404);
});

it('returns 404 when the header secret does not match', function (): void {
    postUpdate(
        ['message' => ['chat' => ['id' => 1], 'text' => '/start abc']],
        'topsecret',
        headerSecret: 'wrong-header',
    )->assertStatus(404);
});

it('processes /start even when the master switch is off so recipients can pre-register', function (): void {
    Settings::set('telegram_enabled', false);
    TelegramAuthToken::create(['token' => 'pre-auth-token', 'label' => 'early']);

    postUpdate([
        'message' => [
            'chat' => ['id' => 5, 'type' => 'private'],
            'from' => ['username' => 'early', 'first_name' => 'Early'],
            'text' => '/start pre-auth-token',
        ],
    ], 'topsecret')->assertStatus(200);

    expect(TelegramRecipient::where('chat_id', 5)->exists())->toBeTrue();
});

it('registers a recipient and consumes the token on /start <valid>', function (): void {
    $token = TelegramAuthToken::create([
        'token' => 'good-token',
        'label' => 'tester',
    ]);

    postUpdate([
        'message' => [
            'chat' => ['id' => 99, 'type' => 'private'],
            'from' => ['username' => 'alice', 'first_name' => 'Alice'],
            'text' => '/start good-token',
        ],
    ], 'topsecret')->assertStatus(200);

    expect(TelegramRecipient::where('chat_id', 99)->exists())->toBeTrue();
    $recipient = TelegramRecipient::where('chat_id', 99)->first();
    expect($recipient->enabled)->toBeTrue();
    expect($recipient->username)->toBe('alice');

    expect($token->fresh()->consumed_at)->not->toBeNull();
    expect($token->fresh()->consumed_by_chat_id)->toBe(99);
});

it('replies with a status digest when a registered recipient sends bare /start', function (): void {
    TelegramRecipient::create([
        'chat_id' => 4242,
        'enabled' => true,
        'authorized_at' => now(),
    ]);

    $tracker = TrackerConfig::create([
        'name' => 'tracker-status',
        'type' => 'jira',
        'enabled' => true,
    ]);
    Project::create([
        'name' => 'StatusProject',
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'STAT',
        'enabled' => true,
    ]);

    postUpdate([
        'message' => [
            'chat' => ['id' => 4242, 'type' => 'private'],
            'from' => ['username' => 'op'],
            'text' => '/start',
        ],
    ], 'topsecret')->assertStatus(200);

    Http::assertSent(function ($r): bool {
        if (! str_contains($r->url(), '/sendMessage')) {
            return false;
        }
        $text = (string) ($r['text'] ?? '');

        return str_contains($text, '<b>ai-team status</b>')
            && str_contains($text, 'StatusProject')
            && str_contains($text, '<b>Poller:</b>')
            && str_contains($text, '<b>Queue:</b>')
            && str_contains($text, '<b>Runs:</b>');
    });
});

it('stays silent on bare /start from an unknown chat', function (): void {
    Http::fake();

    postUpdate([
        'message' => [
            'chat' => ['id' => 999, 'type' => 'private'],
            'from' => ['username' => 'stranger'],
            'text' => '/start',
        ],
    ], 'topsecret')->assertStatus(200);

    Http::assertNothingSent();
});

it('stays silent when a registered recipient re-fires /start with a consumed token', function (): void {
    TelegramAuthToken::create([
        'token' => 'already-used',
        'consumed_at' => now(),
        'consumed_by_chat_id' => 77,
    ]);
    TelegramRecipient::create([
        'chat_id' => 77,
        'enabled' => true,
        'authorized_at' => now(),
    ]);

    Http::fake();

    postUpdate([
        'message' => [
            'chat' => ['id' => 77, 'type' => 'private'],
            'from' => ['username' => 'returning'],
            'text' => '/start already-used',
        ],
    ], 'topsecret')->assertStatus(200);

    // No reply at all — the "invalid token" message would have been a
    // sendMessage POST.
    Http::assertNothingSent();
});

it('rejects reuse of a consumed token', function (): void {
    TelegramAuthToken::create([
        'token' => 'one-shot',
        'consumed_at' => now(),
        'consumed_by_chat_id' => 11,
    ]);

    postUpdate([
        'message' => [
            'chat' => ['id' => 22, 'type' => 'private'],
            'from' => ['username' => 'mallory'],
            'text' => '/start one-shot',
        ],
    ], 'topsecret')->assertStatus(200);

    // No new recipient was registered for the reuse attempt.
    expect(TelegramRecipient::where('chat_id', 22)->exists())->toBeFalse();
});

it('rejects an expired token', function (): void {
    TelegramAuthToken::create([
        'token' => 'expired',
        'expires_at' => now()->subMinute(),
    ]);

    postUpdate([
        'message' => [
            'chat' => ['id' => 33, 'type' => 'private'],
            'from' => ['username' => 'bob'],
            'text' => '/start expired',
        ],
    ], 'topsecret')->assertStatus(200);

    expect(TelegramRecipient::where('chat_id', 33)->exists())->toBeFalse();
});

it('returns 404 when the secret setting itself is empty', function (): void {
    Settings::set('telegram_webhook_secret', '');

    postUpdate(
        ['message' => ['chat' => ['id' => 7], 'text' => '/start whatever']],
        '',
    )->assertStatus(404);
});

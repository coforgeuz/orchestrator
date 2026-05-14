<?php

declare(strict_types=1);

use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
use App\Support\Settings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Settings::flush();
    Config::set('services.telegram.bot_token', 'fake-token');
});

it('ai:telegram:install registers the webhook and publishes /join', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
    ]);

    $this->artisan('ai:telegram:install', ['--url' => 'https://example.com/telegram/webhook/abc'])
        ->assertSuccessful();

    Http::assertSent(fn ($r) => str_contains($r->url(), '/setWebhook')
        && ($r['url'] ?? null) === 'https://example.com/telegram/webhook/abc');
    Http::assertSent(function ($r): bool {
        if (! str_contains($r->url(), '/setMyCommands')) {
            return false;
        }
        $commands = $r['commands'] ?? [];

        return isset($commands[0]['command']) && $commands[0]['command'] === 'join';
    });
});

it('ai:telegram:install generates a webhook secret when missing', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
    ]);

    Settings::set('telegram_webhook_secret', '');

    $this->artisan('ai:telegram:install')->assertSuccessful();

    Settings::flush();
    expect(Settings::string('telegram_webhook_secret'))->not->toBe('');
});

it('ai:telegram:install fails when the bot token is missing', function (): void {
    Config::set('services.telegram.bot_token', '');

    $this->artisan('ai:telegram:install')->assertFailed();
});

it('ai:telegram:poll --once processes /join and registers a recipient regardless of master switch', function (): void {
    Settings::set('telegram_enabled', false);

    TelegramAuthToken::create([
        'token' => 'good-token',
        'label' => 'tester',
    ]);

    Http::fake([
        '*/deleteWebhook*' => Http::response(['ok' => true, 'result' => true], 200),
        '*/getUpdates*' => Http::response([
            'ok' => true,
            'result' => [[
                'update_id' => 42,
                'message' => [
                    'chat' => ['id' => 1234, 'type' => 'private'],
                    'from' => ['username' => 'alice', 'first_name' => 'Alice'],
                    'text' => '/join good-token',
                ],
            ]],
        ], 200),
        '*/sendMessage*' => Http::response(['ok' => true, 'result' => []], 200),
    ]);

    $this->artisan('ai:telegram:poll', ['--once' => true])
        ->assertSuccessful();

    expect(TelegramRecipient::where('chat_id', 1234)->exists())->toBeTrue();
    Settings::flush();
    expect(Settings::int('telegram_last_update_id'))->toBe(42);
});

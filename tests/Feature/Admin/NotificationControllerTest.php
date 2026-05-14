<?php

declare(strict_types=1);

use App\Models\TelegramAuthToken;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

function makeNotificationsAdmin(): User
{
    return User::create([
        'name' => 'Admin',
        'email' => 'notif-admin@example.test',
        'password' => 'secret',
    ]);
}

beforeEach(function (): void {
    Settings::flush();
    Config::set('services.telegram.bot_token', 'fake-token');
    // Fake outbound Telegram so getMe / setWebhook / setMyCommands succeed.
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'aiteambot']], 200),
    ]);
});

it('renders the notifications index for an authenticated admin', function (): void {
    $this->actingAs(makeNotificationsAdmin())
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertSee('Telegram notifications');
});

it('enabling provisions secret + token + webhook + commands and flashes the deep link', function (): void {
    Settings::set('telegram_webhook_secret', '');

    $response = $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect();

    Settings::flush();
    expect(Settings::bool('telegram_enabled'))->toBeTrue();
    expect(Settings::string('telegram_webhook_secret'))->not->toBe('');

    $token = TelegramAuthToken::query()->unconsumed()->unexpired()->first();
    expect($token)->not->toBeNull();

    $response->assertSessionHas('deep_link', fn (?string $link): bool => is_string($link)
        && str_starts_with($link, 'https://t.me/aiteambot?start=')
        && str_ends_with($link, $token->token));

    Http::assertSent(fn ($r) => str_contains($r->url(), '/setWebhook'));
    Http::assertSent(function ($r): bool {
        if (! str_contains($r->url(), '/setMyCommands')) {
            return false;
        }
        $commands = $r['commands'] ?? [];

        return isset($commands[0]['command']) && $commands[0]['command'] === 'join';
    });
});

it('enabling re-uses an existing unconsumed token without minting a new one', function (): void {
    TelegramAuthToken::create([
        'token' => str_repeat('z', 32),
        'label' => 'preexisting',
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect();

    expect(TelegramAuthToken::query()->unconsumed()->unexpired()->count())->toBe(1);
});

it('renders the deep link on the first request after enable, then never again', function (): void {
    $admin = makeNotificationsAdmin();

    $this->actingAs($admin)
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect();

    // First GET consumes the flash and renders the link.
    $this->actingAs($admin)
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertSee('https://t.me/');

    // Subsequent reload no longer surfaces it.
    $this->actingAs($admin)
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertDontSee('https://t.me/');
});

it('enabling without TELEGRAM_BOT_TOKEN flashes an error and skips Telegram calls', function (): void {
    Config::set('services.telegram.bot_token', '');
    Http::fake();

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(Settings::bool('telegram_enabled'))->toBeTrue();
    Http::assertNothingSent();
});

it('disabling deletes the webhook on Telegram and mints no tokens', function (): void {
    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), [])
        ->assertRedirect();

    expect(Settings::bool('telegram_enabled'))->toBeFalse();
    expect(TelegramAuthToken::count())->toBe(0);

    Http::assertSent(fn ($r) => str_contains($r->url(), '/deleteWebhook'));
});

it('disabling without TELEGRAM_BOT_TOKEN does not hit Telegram', function (): void {
    Config::set('services.telegram.bot_token', '');
    Http::fake();

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), [])
        ->assertRedirect();

    Http::assertNothingSent();
});

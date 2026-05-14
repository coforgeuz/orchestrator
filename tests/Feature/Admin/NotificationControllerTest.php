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
    // getMe returns the bot username so the deep link renders.
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'aiteambot']], 200),
    ]);
});

it('renders the page', function (): void {
    $this->actingAs(makeNotificationsAdmin())
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertSee('Telegram notifications');
});

it('renders the deep link in the form while currently disabled', function (): void {
    $this->actingAs(makeNotificationsAdmin())
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertSee('https://t.me/aiteambot?start=');

    // Token was minted on demand for the preview.
    expect(TelegramAuthToken::query()->unconsumed()->unexpired()->count())->toBe(1);
});

it('does not render the deep link once the integration is enabled', function (): void {
    Settings::set('telegram_enabled', true);

    $this->actingAs(makeNotificationsAdmin())
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertDontSee('https://t.me/');
});

it('saving with enabled=on persists the flag and does not call Telegram', function (): void {
    Http::fake();

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect();

    expect(Settings::bool('telegram_enabled'))->toBeTrue();
    Http::assertNothingSent();
});

it('saving with enabled=off persists the flag and does not call Telegram', function (): void {
    Settings::set('telegram_enabled', true);
    Http::fake();

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), [])
        ->assertRedirect();

    expect(Settings::bool('telegram_enabled'))->toBeFalse();
    Http::assertNothingSent();
});

it('the deep link is hidden by default and reuses the existing token on reload', function (): void {
    $admin = makeNotificationsAdmin();

    $this->actingAs($admin)
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertSee('id="telegram-deep-link-row" style="display:none;"', false);

    // Reload should not pile up extra tokens.
    $this->actingAs($admin)
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk();

    expect(TelegramAuthToken::query()->unconsumed()->unexpired()->count())->toBe(1);
});

it('shows a warning banner when TELEGRAM_BOT_TOKEN is missing and skips the deep link', function (): void {
    Config::set('services.telegram.bot_token', '');
    Http::fake();

    $this->actingAs(makeNotificationsAdmin())
        ->get(route('admin.notifications.telegram.index'))
        ->assertOk()
        ->assertSee('TELEGRAM_BOT_TOKEN is not set')
        ->assertDontSee('https://t.me/');

    Http::assertNothingSent();
});

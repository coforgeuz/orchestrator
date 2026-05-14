<?php

declare(strict_types=1);

use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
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
    // Fake outbound Telegram so getMe / setWebhook / sendMessage succeed.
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

it('enabling auto-generates the webhook secret and mints a join token', function (): void {
    Settings::set('telegram_webhook_secret', '');

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect();

    Settings::flush();
    expect(Settings::bool('telegram_enabled'))->toBeTrue();
    expect(Settings::string('telegram_webhook_secret'))->not->toBe('');
    expect(TelegramAuthToken::query()->unconsumed()->unexpired()->count())->toBe(1);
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

it('enabling publishes /join in the bot command menu', function (): void {
    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect();

    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), '/setMyCommands')) {
            return false;
        }
        $commands = $request['commands'] ?? [];

        return is_array($commands)
            && isset($commands[0]['command'])
            && $commands[0]['command'] === 'join';
    });
});

it('enabling without TELEGRAM_BOT_TOKEN flashes an error but still flips the switch', function (): void {
    Config::set('services.telegram.bot_token', '');

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), ['enabled' => '1'])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(Settings::bool('telegram_enabled'))->toBeTrue();
});

it('disabling does not mint tokens or hit Telegram', function (): void {
    Http::fake();

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), [])
        ->assertRedirect();

    expect(Settings::bool('telegram_enabled'))->toBeFalse();
    expect(TelegramAuthToken::count())->toBe(0);
    Http::assertNothingSent();
});

it('rotateToken consumes outstanding tokens and mints a fresh one', function (): void {
    $old = TelegramAuthToken::create([
        'token' => str_repeat('a', 32),
        'label' => 'old',
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs(makeNotificationsAdmin())
        ->post(route('admin.notifications.telegram.rotate-token'))
        ->assertRedirect();

    expect($old->fresh()->consumed_at)->not->toBeNull();
    expect(TelegramAuthToken::query()->unconsumed()->unexpired()->count())->toBe(1);
});

it('updateRecipient flips the enabled flag', function (): void {
    $recipient = TelegramRecipient::create([
        'chat_id' => 555,
        'username' => 'someone',
        'display_name' => 'Some One',
        'enabled' => true,
        'authorized_at' => now(),
    ]);

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.recipients.update', $recipient), [
            'enabled' => '0',
        ])->assertRedirect();

    expect($recipient->fresh()->enabled)->toBeFalse();
});

it('destroyRecipient deletes the row', function (): void {
    $recipient = TelegramRecipient::create([
        'chat_id' => 666,
        'enabled' => true,
    ]);

    $this->actingAs(makeNotificationsAdmin())
        ->delete(route('admin.notifications.telegram.recipients.destroy', $recipient))
        ->assertRedirect();

    expect(TelegramRecipient::find($recipient->id))->toBeNull();
});

it('setWebhook calls the Telegram API with the stored secret and publishes the command menu', function (): void {
    Settings::set('telegram_webhook_secret', 'shh');

    $this->actingAs(makeNotificationsAdmin())
        ->post(route('admin.notifications.telegram.webhook.set'), [
            'webhook_url' => 'https://example.com/telegram/webhook/shh',
        ])->assertRedirect();

    Http::assertSent(function ($request): bool {
        return str_contains($request->url(), '/setWebhook')
            && ($request['url'] ?? null) === 'https://example.com/telegram/webhook/shh'
            && ($request['secret_token'] ?? null) === 'shh';
    });
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/setMyCommands'));
});

it('deleteWebhook calls the Telegram API', function (): void {
    $this->actingAs(makeNotificationsAdmin())
        ->delete(route('admin.notifications.telegram.webhook.delete'))
        ->assertRedirect();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/deleteWebhook'));
});

it('test fans out one sendMessage per enabled recipient and ignores transport errors', function (): void {
    Settings::set('telegram_bot_username', 'aiteambot');

    TelegramRecipient::create(['chat_id' => 1001, 'enabled' => true]);
    TelegramRecipient::create(['chat_id' => 1002, 'enabled' => true]);
    TelegramRecipient::create(['chat_id' => 1003, 'enabled' => false]);

    $calls = 0;
    Http::fake([
        'api.telegram.org/*' => function () use (&$calls) {
            $calls++;
            if ($calls === 2) {
                return Http::response(['ok' => false, 'description' => 'boom'], 500);
            }

            return Http::response(['ok' => true, 'result' => []], 200);
        },
    ]);

    $this->actingAs(makeNotificationsAdmin())
        ->post(route('admin.notifications.telegram.test'))
        ->assertRedirect()
        ->assertSessionHas('status');

    Http::assertSentCount(2);
});

it('test flashes an error when no enabled recipients exist', function (): void {
    TelegramRecipient::create(['chat_id' => 9, 'enabled' => false]);

    $this->actingAs(makeNotificationsAdmin())
        ->post(route('admin.notifications.telegram.test'))
        ->assertRedirect()
        ->assertSessionHas('error');
});

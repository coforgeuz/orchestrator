<?php

declare(strict_types=1);

use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
use App\Models\User;
use App\Support\Settings;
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

it('update preserves the existing bot token when the password field is left blank', function (): void {
    Settings::set('telegram_bot_token', 'original-token');

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), [
            'enabled' => '1',
            'bot_token' => '',
            'notify_completed' => '1',
            'notify_failed' => '1',
            'notify_paused' => '1',
        ])->assertRedirect(route('admin.notifications.telegram.index'));

    Settings::flush();
    expect(Settings::string('telegram_bot_token'))->toBe('original-token');
    expect(Settings::bool('telegram_enabled'))->toBeTrue();
});

it('update generates a webhook secret when missing', function (): void {
    Settings::set('telegram_bot_token', 'tok');
    Settings::set('telegram_webhook_secret', '');

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), [
            'enabled' => '1',
        ])->assertRedirect();

    Settings::flush();
    expect(Settings::string('telegram_webhook_secret'))->not->toBe('');
});

it('update records the bot username returned by getMe', function (): void {
    Settings::set('telegram_bot_token', 'tok');

    $this->actingAs(makeNotificationsAdmin())
        ->put(route('admin.notifications.telegram.update'), [
            'enabled' => '1',
        ])->assertRedirect();

    Settings::flush();
    expect(Settings::string('telegram_bot_username'))->toBe('aiteambot');
});

it('storeToken creates a row with the expected expiry', function (): void {
    $this->actingAs(makeNotificationsAdmin())
        ->post(route('admin.notifications.telegram.tokens.store'), [
            'label' => 'alice',
            'ttl_hours' => 48,
        ])->assertRedirect();

    $token = TelegramAuthToken::first();
    expect($token)->not->toBeNull();
    expect($token->label)->toBe('alice');
    expect(strlen($token->token))->toBe(32);
    expect($token->expires_at)->not->toBeNull();
    expect((int) round($token->expires_at->diffInHours(now(), true)))->toBeGreaterThanOrEqual(47);
});

it('destroyToken deletes the row', function (): void {
    $token = TelegramAuthToken::create([
        'token' => str_repeat('a', 32),
        'label' => 'doomed',
        'expires_at' => now()->addHour(),
    ]);

    $this->actingAs(makeNotificationsAdmin())
        ->delete(route('admin.notifications.telegram.tokens.destroy', $token))
        ->assertRedirect();

    expect(TelegramAuthToken::find($token->id))->toBeNull();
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

it('setWebhook calls the Telegram API with the stored secret', function (): void {
    Settings::set('telegram_bot_token', 'tok');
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
});

it('deleteWebhook calls the Telegram API', function (): void {
    Settings::set('telegram_bot_token', 'tok');

    $this->actingAs(makeNotificationsAdmin())
        ->delete(route('admin.notifications.telegram.webhook.delete'))
        ->assertRedirect();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/deleteWebhook'));
});

it('test fans out one sendMessage per enabled recipient and ignores transport errors', function (): void {
    Settings::set('telegram_bot_token', 'tok');
    Settings::set('telegram_bot_username', 'aiteambot');

    TelegramRecipient::create(['chat_id' => 1001, 'enabled' => true]);
    TelegramRecipient::create(['chat_id' => 1002, 'enabled' => true]);
    TelegramRecipient::create(['chat_id' => 1003, 'enabled' => false]);

    // One recipient's POST will fail; the controller must still redirect with
    // a status flash, not surface an exception.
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

    // Two enabled recipients → two attempts (one OK, one failure swallowed).
    Http::assertSentCount(2);
});

it('test flashes an error when no enabled recipients exist', function (): void {
    Settings::set('telegram_bot_token', 'tok');

    TelegramRecipient::create(['chat_id' => 9, 'enabled' => false]);

    $this->actingAs(makeNotificationsAdmin())
        ->post(route('admin.notifications.telegram.test'))
        ->assertRedirect()
        ->assertSessionHas('error');
});

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
use App\Support\Settings;
use App\Telegram\TelegramClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Admin-facing operator surface for outbound notifications. Today only
 * Telegram is wired in; the controller is namespaced so Slack/email can
 * land here later without another sidebar entry.
 */
final class NotificationController extends Controller
{
    public function __construct(private readonly TelegramClient $client) {}

    public function index(): View
    {
        $tokens = TelegramAuthToken::query()
            ->unconsumed()
            ->unexpired()
            ->orderByDesc('id')
            ->get();

        $botUsername = trim(Settings::string('telegram_bot_username', ''));

        $tokens = $tokens->map(function (TelegramAuthToken $token) use ($botUsername): TelegramAuthToken {
            $token->deep_link = $botUsername !== ''
                ? 'https://t.me/'.$botUsername.'?start='.$token->token
                : null;

            return $token;
        });

        return view('admin.notifications.telegram.index', [
            'enabled' => Settings::bool('telegram_enabled', false),
            'botUsername' => $botUsername,
            'hasBotToken' => trim(Settings::string('telegram_bot_token', '')) !== '',
            'hasWebhookSecret' => trim(Settings::string('telegram_webhook_secret', '')) !== '',
            'notifyCompleted' => Settings::bool('telegram_notify_completed', true),
            'notifyFailed' => Settings::bool('telegram_notify_failed', true),
            'notifyPaused' => Settings::bool('telegram_notify_paused', true),
            'recipients' => TelegramRecipient::orderBy('id')->get(),
            'tokens' => $tokens,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'bot_token' => ['nullable', 'string', 'max:255'],
            'notify_completed' => ['nullable', 'boolean'],
            'notify_failed' => ['nullable', 'boolean'],
            'notify_paused' => ['nullable', 'boolean'],
        ]);

        Settings::set('telegram_enabled', (bool) ($data['enabled'] ?? false));
        Settings::set('telegram_notify_completed', (bool) ($data['notify_completed'] ?? false));
        Settings::set('telegram_notify_failed', (bool) ($data['notify_failed'] ?? false));
        Settings::set('telegram_notify_paused', (bool) ($data['notify_paused'] ?? false));

        // Only overwrite the bot token when a non-empty value is posted, so
        // submitting the form without retyping the token preserves it (same
        // pattern as TrackerConfigController::api_token).
        $newToken = trim((string) ($data['bot_token'] ?? ''));
        if ($newToken !== '') {
            Settings::set('telegram_bot_token', $newToken);
        }

        if (trim(Settings::string('telegram_webhook_secret', '')) === '') {
            Settings::set('telegram_webhook_secret', Str::random(40));
        }

        $status = 'Notification settings saved.';
        $error = null;

        if (trim(Settings::string('telegram_bot_token', '')) !== '') {
            try {
                $me = $this->client->getMe();
                $username = is_string($me['username'] ?? null) ? (string) $me['username'] : '';
                if ($username !== '') {
                    Settings::set('telegram_bot_username', $username);
                    $status .= " Bot identified as @{$username}.";
                } else {
                    $error = 'Telegram getMe returned an empty username; deep links may be incomplete.';
                }
            } catch (Throwable $e) {
                $error = 'Telegram getMe failed: '.$e->getMessage();
            }
        }

        $redirect = redirect()->route('admin.notifications.telegram.index')->with('status', $status);
        if ($error !== null) {
            $redirect = $redirect->with('error', $error);
        }

        return $redirect;
    }

    public function setWebhook(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'webhook_url' => ['required', 'string', 'url', 'max:2048'],
        ]);

        $secret = Settings::string('telegram_webhook_secret', '');

        try {
            $this->client->setWebhook($data['webhook_url'], $secret);
        } catch (Throwable $e) {
            return redirect()
                ->route('admin.notifications.telegram.index')
                ->with('error', 'setWebhook failed: '.$e->getMessage());
        }

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', "Webhook registered at {$data['webhook_url']}.");
    }

    public function deleteWebhook(): RedirectResponse
    {
        try {
            $this->client->deleteWebhook();
        } catch (Throwable $e) {
            return redirect()
                ->route('admin.notifications.telegram.index')
                ->with('error', 'deleteWebhook failed: '.$e->getMessage());
        }

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', 'Webhook cleared on Telegram.');
    }

    public function storeToken(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
            'ttl_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
        ]);

        $ttlHours = (int) ($data['ttl_hours'] ?? 24);

        TelegramAuthToken::create([
            'token' => Str::random(32),
            'label' => $data['label'] ?? null,
            'expires_at' => now()->addHours($ttlHours),
        ]);

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', 'Auth token issued.');
    }

    public function destroyToken(TelegramAuthToken $token): RedirectResponse
    {
        $token->delete();

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', 'Auth token revoked.');
    }

    public function updateRecipient(TelegramRecipient $recipient, Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
        ]);

        $recipient->update(['enabled' => (bool) ($data['enabled'] ?? false)]);

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', "Recipient {$recipient->chat_id} updated.");
    }

    public function destroyRecipient(TelegramRecipient $recipient): RedirectResponse
    {
        $chatId = $recipient->chat_id;
        $recipient->delete();

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', "Recipient {$chatId} removed.");
    }

    public function test(): RedirectResponse
    {
        $recipients = TelegramRecipient::where('enabled', true)->get();
        if ($recipients->isEmpty()) {
            return redirect()
                ->route('admin.notifications.telegram.index')
                ->with('error', 'No enabled recipients. Issue a deep-link auth token first.');
        }

        $botUsername = trim(Settings::string('telegram_bot_username', '')) ?: 'unknown';
        $text = "ai-team test notification from @{$botUsername}";

        $sent = 0;
        $failed = 0;
        foreach ($recipients as $recipient) {
            try {
                $this->client->sendMessage((int) $recipient->chat_id, $text);
                $sent++;
            } catch (Throwable) {
                $failed++;
            }
        }

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', "Test broadcast: sent={$sent} failed={$failed}.");
    }
}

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
 *
 * The bot token itself lives in config/services.telegram.bot_token (env
 * TELEGRAM_BOT_TOKEN). This screen is just an enable toggle plus the
 * /join TOKEN flow operators hand out to recipients.
 */
final class NotificationController extends Controller
{
    public function __construct(private readonly TelegramClient $client) {}

    public function index(): View
    {
        $enabled = Settings::bool('telegram_enabled', false);
        $token = $this->currentToken();
        $botUsername = $this->botUsername();

        return view('admin.notifications.telegram.index', [
            'enabled' => $enabled,
            'botConfigured' => $this->botConfigured(),
            'botUsername' => $botUsername,
            'hasWebhookSecret' => trim(Settings::string('telegram_webhook_secret', '')) !== '',
            'token' => $token,
            'joinCommand' => $token !== null ? '/join '.$token->token : null,
            'deepLink' => ($token !== null && $botUsername !== '')
                ? 'https://t.me/'.$botUsername.'?start='.$token->token
                : null,
            'recipients' => TelegramRecipient::orderBy('id')->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
        ]);

        $enabled = (bool) ($data['enabled'] ?? false);
        Settings::set('telegram_enabled', $enabled);

        if (! $enabled) {
            return redirect()
                ->route('admin.notifications.telegram.index')
                ->with('status', 'Telegram notifications disabled.');
        }

        if (! $this->botConfigured()) {
            return redirect()
                ->route('admin.notifications.telegram.index')
                ->with('error', 'TELEGRAM_BOT_TOKEN is not set in .env — enable saved but messages will fail to send.');
        }

        if (trim(Settings::string('telegram_webhook_secret', '')) === '') {
            Settings::set('telegram_webhook_secret', Str::random(40));
        }

        if ($this->currentToken() === null) {
            TelegramAuthToken::create([
                'token' => Str::random(32),
                'label' => 'auto-generated',
                'expires_at' => now()->addDays(30),
            ]);
        }

        $statuses = ['Telegram notifications enabled. Share the /join command with anyone who should receive notifications.'];
        $error = null;

        try {
            $this->client->setMyCommands([
                ['command' => 'join', 'description' => 'Join ai-team notifications using a join token.'],
            ]);
            $statuses[] = '/join is now registered in the bot menu.';
        } catch (Throwable $e) {
            $error = 'setMyCommands failed: '.$e->getMessage();
        }

        $redirect = redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', implode(' ', $statuses));

        if ($error !== null) {
            $redirect = $redirect->with('error', $error);
        }

        return $redirect;
    }

    public function rotateToken(): RedirectResponse
    {
        TelegramAuthToken::query()->unconsumed()->update(['consumed_at' => now()]);

        TelegramAuthToken::create([
            'token' => Str::random(32),
            'label' => 'auto-generated',
            'expires_at' => now()->addDays(30),
        ]);

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', 'New join token issued — previous tokens are no longer valid.');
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

        $status = "Webhook registered at {$data['webhook_url']}.";
        $error = null;
        try {
            $this->client->setMyCommands([
                ['command' => 'join', 'description' => 'Join ai-team notifications using a join token.'],
            ]);
            $status .= ' /join is published in the bot command menu.';
        } catch (Throwable $e) {
            $error = 'setMyCommands failed: '.$e->getMessage();
        }

        $redirect = redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', $status);

        if ($error !== null) {
            $redirect = $redirect->with('error', $error);
        }

        return $redirect;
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
                ->with('error', 'No enabled recipients. Share the /join command first.');
        }

        $text = 'ai-team test notification from @'.($this->botUsername() ?: 'bot');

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

    /**
     * The active unconsumed, unexpired token recipients should `/join`
     * with. We expose at most one at a time; rotateToken() lets operators
     * mint a fresh one without leaving multiple valid tokens floating.
     */
    private function currentToken(): ?TelegramAuthToken
    {
        return TelegramAuthToken::query()
            ->unconsumed()
            ->unexpired()
            ->orderByDesc('id')
            ->first();
    }

    private function botConfigured(): bool
    {
        return trim((string) config('services.telegram.bot_token', '')) !== '';
    }

    /**
     * Bot username resolved lazily via getMe so the deep link renders the
     * right @handle without operators having to type it. Cached in
     * ai_settings to avoid hitting Telegram on every page load.
     */
    private function botUsername(): string
    {
        $cached = trim(Settings::string('telegram_bot_username', ''));
        if ($cached !== '') {
            return $cached;
        }

        if (! $this->botConfigured()) {
            return '';
        }

        try {
            $me = $this->client->getMe();
            $username = is_string($me['username'] ?? null) ? (string) $me['username'] : '';
            if ($username !== '') {
                Settings::set('telegram_bot_username', $username);
            }

            return $username;
        } catch (Throwable) {
            return '';
        }
    }
}

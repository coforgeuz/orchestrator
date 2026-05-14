<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TelegramAuthToken;
use App\Support\Settings;
use App\Telegram\TelegramClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Admin surface for outbound notifications. The bot token is a static
 * app credential (config/services.telegram.bot_token) — this screen is
 * just a master enable/disable. Enabling provisions the webhook + bot
 * command menu and mints a join token; the resulting one-click deep
 * link is flashed back to the operator once, then disappears on reload.
 */
final class NotificationController extends Controller
{
    public function __construct(private readonly TelegramClient $client) {}

    public function index(): View
    {
        return view('admin.notifications.telegram.index', [
            'enabled' => Settings::bool('telegram_enabled', false),
            'botConfigured' => $this->botConfigured(),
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
            $errors = [];
            if ($this->botConfigured()) {
                try {
                    $this->client->deleteWebhook();
                } catch (Throwable $e) {
                    $errors[] = 'deleteWebhook failed: '.$e->getMessage();
                }
            }

            $redirect = redirect()
                ->route('admin.notifications.telegram.index')
                ->with('status', 'Telegram notifications disabled.');

            if ($errors !== []) {
                $redirect = $redirect->with('error', implode(' ', $errors));
            }

            return $redirect;
        }

        if (! $this->botConfigured()) {
            return redirect()
                ->route('admin.notifications.telegram.index')
                ->with('error', 'TELEGRAM_BOT_TOKEN is not set in .env — set it before enabling notifications.');
        }

        if (trim(Settings::string('telegram_webhook_secret', '')) === '') {
            Settings::set('telegram_webhook_secret', Str::random(40));
        }

        $token = $this->ensureToken();

        $errors = [];

        try {
            $this->client->setWebhook(
                url: url('/telegram/webhook/'.Settings::string('telegram_webhook_secret', '')),
                secret: Settings::string('telegram_webhook_secret', ''),
            );
        } catch (Throwable $e) {
            $errors[] = 'setWebhook failed: '.$e->getMessage();
        }

        try {
            $this->client->setMyCommands([
                ['command' => 'join', 'description' => 'Join ai-team notifications using a join token.'],
            ]);
        } catch (Throwable $e) {
            $errors[] = 'setMyCommands failed: '.$e->getMessage();
        }

        $username = $this->botUsername();
        $deepLink = $username !== ''
            ? 'https://t.me/'.$username.'?start='.$token->token
            : null;

        $redirect = redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', 'Telegram notifications enabled.')
            ->with('deep_link', $deepLink);

        if ($errors !== []) {
            $redirect = $redirect->with('error', implode(' ', $errors));
        }

        return $redirect;
    }

    /**
     * Reuses the active unconsumed token when one exists so repeated
     * enables don't pile up forever-valid links; otherwise mints a fresh
     * 30-day token.
     */
    private function ensureToken(): TelegramAuthToken
    {
        $existing = TelegramAuthToken::query()
            ->unconsumed()
            ->unexpired()
            ->orderByDesc('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return TelegramAuthToken::create([
            'token' => Str::random(32),
            'label' => 'auto-generated',
            'expires_at' => now()->addDays(30),
        ]);
    }

    private function botConfigured(): bool
    {
        return trim((string) config('services.telegram.bot_token', '')) !== '';
    }

    /**
     * Bot username resolved lazily via getMe so the deep link renders the
     * right @handle without operators having to type it. Cached in
     * ai_settings to avoid hitting Telegram on every enable.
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

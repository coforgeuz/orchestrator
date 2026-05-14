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
 * app credential (config/services.telegram.bot_token) and webhook
 * registration is a one-shot infrastructure task handled by
 * `ai:telegram:install` (production) or `ai:telegram:poll` (dev).
 *
 * This page only owns the runtime master switch and surfacing the
 * join-link deep URL operators hand out. The deep link is rendered
 * hidden when the integration is currently disabled; ticking the
 * enable checkbox reveals it client-side so the operator can copy it
 * before clicking Save. Once enabled is persisted, the link block is
 * not re-rendered at all.
 */
final class NotificationController extends Controller
{
    public function __construct(private readonly TelegramClient $client) {}

    public function index(): View
    {
        $enabled = Settings::bool('telegram_enabled', false);

        $deepLink = $enabled ? null : $this->renderDeepLink();

        return view('admin.notifications.telegram.index', [
            'enabled' => $enabled,
            'botConfigured' => $this->botConfigured(),
            'deepLink' => $deepLink,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
        ]);

        $enabled = (bool) ($data['enabled'] ?? false);
        Settings::set('telegram_enabled', $enabled);

        return redirect()
            ->route('admin.notifications.telegram.index')
            ->with('status', $enabled
                ? 'Telegram notifications enabled.'
                : 'Telegram notifications disabled.');
    }

    /**
     * Resolves the join-link deep URL, minting a token on demand so the
     * preview is always renderable. Returns null when we cannot build a
     * link (bot token missing → can't resolve username).
     */
    private function renderDeepLink(): ?string
    {
        if (! $this->botConfigured()) {
            return null;
        }

        $username = $this->botUsername();
        if ($username === '') {
            return null;
        }

        $token = $this->ensureToken();

        return 'https://t.me/'.$username.'?start='.$token->token;
    }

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

    private function botUsername(): string
    {
        $cached = trim(Settings::string('telegram_bot_username', ''));
        if ($cached !== '') {
            return $cached;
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

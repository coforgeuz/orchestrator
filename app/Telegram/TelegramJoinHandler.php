<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
use App\Support\AiTeamLog;
use Throwable;

/**
 * Single source of truth for the deep-link auth flow. Telegram triggers
 * `/start <token>` automatically when someone opens a
 * `https://t.me/<bot>?start=<token>` link — that's the only command we
 * react to. Anything else is intentionally ignored (no help fallback)
 * so the bot is silent unless the user actually authenticated.
 */
final class TelegramJoinHandler
{
    public function __construct(private readonly TelegramClient $client) {}

    /**
     * Process a Telegram `update` payload. Returns true when a `/start`
     * command was successfully consumed.
     *
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): bool
    {
        $message = is_array($update['message'] ?? null) ? $update['message'] : [];
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $text = is_string($message['text'] ?? null) ? trim((string) $message['text']) : '';
        $chatId = isset($chat['id']) && is_numeric($chat['id']) ? (int) $chat['id'] : null;

        if ($chatId === null) {
            return false;
        }

        if (preg_match('/^\/start\s+(\S+)$/', $text, $m) !== 1) {
            // Silent on anything that isn't a deep-link /start <token>.
            // Doubles avoided: no fallback reply means there's no second
            // message racing the auth success message when Telegram
            // delivers a bare /start alongside the parameterised one.
            return false;
        }

        return $this->processJoin($chatId, $m[1], $chat, $from);
    }

    /**
     * @param  array<string, mixed>  $chat
     * @param  array<string, mixed>  $from
     */
    private function processJoin(int $chatId, string $token, array $chat, array $from): bool
    {
        /** @var TelegramAuthToken|null $row */
        $row = TelegramAuthToken::query()
            ->where('token', $token)
            ->unconsumed()
            ->unexpired()
            ->first();

        if ($row === null) {
            // Idempotency: if this chat is already a registered recipient
            // we're almost certainly looking at a re-fire of the same
            // /start <token> (duplicate poll instance, double-click of
            // the deep link, etc.). Stay silent — the "invalid token"
            // reply would arrive right after the success reply and
            // confuse the user.
            if (TelegramRecipient::query()->where('chat_id', $chatId)->exists()) {
                return false;
            }

            $this->safeSend(
                $chatId,
                '⚠️ Invalid or expired token. Ask an operator for a fresh invite link.',
            );

            return false;
        }

        $username = is_string($from['username'] ?? null) ? (string) $from['username'] : null;
        $displayName = trim(
            (string) ($from['first_name'] ?? '').' '.(string) ($from['last_name'] ?? '')
        );
        if ($displayName === '') {
            $displayName = is_string($chat['title'] ?? null) ? (string) $chat['title'] : null;
        }

        $row->forceFill([
            'consumed_at' => now(),
            'consumed_by_chat_id' => $chatId,
        ])->save();

        $recipient = TelegramRecipient::query()->where('chat_id', $chatId)->first();
        if ($recipient === null) {
            TelegramRecipient::create([
                'chat_id' => $chatId,
                'username' => $username,
                'display_name' => $displayName ?: null,
                'enabled' => true,
                'authorized_at' => now(),
            ]);
        } else {
            $recipient->forceFill([
                'enabled' => true,
                'username' => $username ?: $recipient->username,
                'display_name' => $displayName !== '' ? $displayName : $recipient->display_name,
                'authorized_at' => now(),
            ])->save();
        }

        AiTeamLog::info('[ai-team] telegram recipient authorized', [
            'action' => 'telegram.authorized',
            'chat_id' => $chatId,
            'username' => $username,
            'token_id' => $row->id,
        ]);

        $this->safeSend(
            $chatId,
            "✅ <b>You're in.</b> You'll get notifications for completed, failed, and paused runs.",
        );

        return true;
    }

    private function safeSend(int $chatId, string $text): void
    {
        try {
            $this->client->sendMessage($chatId, $text, parseMode: 'HTML');
        } catch (Throwable $e) {
            AiTeamLog::warning('[ai-team] telegram reply failed', [
                'action' => 'telegram.reply.failed',
                'chat_id' => $chatId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}

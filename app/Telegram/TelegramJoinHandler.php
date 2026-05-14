<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
use App\Support\AiTeamLog;
use Throwable;

/**
 * Single source of truth for the `/join <token>` flow. Both the webhook
 * controller and the long-polling artisan command parse Telegram
 * `update` payloads and forward them here, so the auth/upsert/reply
 * logic stays consistent regardless of how the update arrived.
 */
final class TelegramJoinHandler
{
    public function __construct(private readonly TelegramClient $client) {}

    /**
     * Process a Telegram `update` payload. Returns true when a `/join`
     * command was successfully consumed (used by the poller for logging
     * — has no effect on transport).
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

        if (preg_match('/^\/(?:join|start)\s+(\S+)$/', $text, $m) === 1) {
            return $this->processJoin($chatId, $m[1], $chat, $from);
        }

        $this->safeSend($chatId,
            'Hi! Send `/join <token>` with the token shown in Admin → Notifications to receive run notifications.',
        );

        return false;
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
            $this->safeSend($chatId, 'Invalid or expired token. Ask an operator for a fresh link.');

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

        $this->safeSend($chatId,
            "Notifications enabled. You'll get pings for completed, failed, and paused runs.",
        );

        return true;
    }

    private function safeSend(int $chatId, string $text): void
    {
        try {
            $this->client->sendMessage($chatId, $text);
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

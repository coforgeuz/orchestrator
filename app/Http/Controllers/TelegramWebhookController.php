<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\TelegramAuthToken;
use App\Models\TelegramRecipient;
use App\Support\AiTeamLog;
use App\Support\Settings;
use App\Telegram\TelegramClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Handles inbound Telegram Bot API webhook updates. The only command we
 * support is `/join <token>` — Admin → Notifications shows the active
 * unconsumed token; recipients send `/join <token>` to the bot to
 * register. On a valid token we mark it consumed and upsert a
 * TelegramRecipient keyed by chat_id, so subsequent notifications fan
 * out to them.
 *
 * The route is unauthenticated by design (Telegram has no Laravel session)
 * but is locked down by:
 *   - the {secret} path segment matching telegram_webhook_secret, and
 *   - the X-Telegram-Bot-Api-Secret-Token request header matching the
 *     same secret (set by `setWebhook`'s `secret_token` parameter).
 *
 * CSRF is exempted in bootstrap/app.php for `telegram/webhook/*`.
 */
final class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, string $secret, TelegramClient $client): Response
    {
        $expected = trim(Settings::string('telegram_webhook_secret', ''));

        if ($expected === '' || ! hash_equals($expected, $secret)) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        $header = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if (! hash_equals($expected, $header)) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        // Master switch off: acknowledge so Telegram doesn't retry forever,
        // but do nothing.
        if (! Settings::bool('telegram_enabled', false)) {
            return response('', Response::HTTP_OK);
        }

        $update = (array) $request->json()->all();
        $message = is_array($update['message'] ?? null) ? $update['message'] : [];
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $text = is_string($message['text'] ?? null) ? trim((string) $message['text']) : '';
        $chatId = isset($chat['id']) && is_numeric($chat['id']) ? (int) $chat['id'] : null;

        if ($chatId === null) {
            return response('', Response::HTTP_OK);
        }

        if (preg_match('/^\/(?:join|start)\s+(\S+)$/', $text, $m) === 1) {
            $this->handleJoin($client, $chatId, $m[1], $chat, $from);

            return response('', Response::HTTP_OK);
        }

        $this->safeSend($client, $chatId,
            'Hi! Send `/join <token>` with the token shown in Admin → Notifications to receive run notifications.',
        );

        return response('', Response::HTTP_OK);
    }

    /**
     * @param  array<string, mixed>  $chat
     * @param  array<string, mixed>  $from
     */
    private function handleJoin(TelegramClient $client, int $chatId, string $token, array $chat, array $from): void
    {
        /** @var TelegramAuthToken|null $row */
        $row = TelegramAuthToken::query()
            ->where('token', $token)
            ->unconsumed()
            ->unexpired()
            ->first();

        if ($row === null) {
            $this->safeSend($client, $chatId, 'Invalid or expired token. Ask an operator for a fresh link.');

            return;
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

        $this->safeSend($client, $chatId,
            "Notifications enabled. You'll get pings for completed, failed, and paused runs.",
        );
    }

    private function safeSend(TelegramClient $client, int $chatId, string $text): void
    {
        try {
            $client->sendMessage($chatId, $text);
        } catch (Throwable $e) {
            AiTeamLog::warning('[ai-team] telegram webhook reply failed', [
                'action' => 'telegram.reply.failed',
                'chat_id' => $chatId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}

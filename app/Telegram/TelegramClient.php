<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin HTTPS wrapper over the Telegram Bot API. Reads the bot token from
 * ai_settings on every call so an operator can rotate it without app
 * restart. Failures bubble up as RuntimeException; the higher-level
 * TelegramNotifier is responsible for swallowing them so the orchestrator
 * is never broken by a Telegram outage.
 */
final class TelegramClient
{
    private const BASE_URL = 'https://api.telegram.org';

    public function sendMessage(int $chatId, string $text): void
    {
        $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ]);
    }

    public function setWebhook(string $url, string $secret): void
    {
        $payload = [
            'url' => $url,
            'allowed_updates' => ['message'],
        ];
        if ($secret !== '') {
            $payload['secret_token'] = $secret;
        }

        $this->call('setWebhook', $payload);
    }

    public function deleteWebhook(): void
    {
        $this->call('deleteWebhook', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMe(): array
    {
        return $this->call('getMe', []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $method, array $payload): array
    {
        $token = trim(Settings::string('telegram_bot_token', ''));
        if ($token === '') {
            throw new RuntimeException('telegram_bot_token is empty; set it via Admin → Notifications or Admin → Settings.');
        }

        $url = self::BASE_URL.'/bot'.$token.'/'.$method;

        $response = Http::asJson()
            ->acceptJson()
            ->post($url, $payload);

        $body = (array) $response->json();

        if (! $response->successful() || ($body['ok'] ?? false) !== true) {
            $description = is_string($body['description'] ?? null) ? $body['description'] : 'unknown error';
            throw new RuntimeException(sprintf(
                'Telegram API %s failed (status=%d): %s',
                $method,
                $response->status(),
                $description,
            ));
        }

        return is_array($body['result'] ?? null) ? $body['result'] : [];
    }
}

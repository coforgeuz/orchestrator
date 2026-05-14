<?php

declare(strict_types=1);

namespace App\Telegram;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin HTTPS wrapper over the Telegram Bot API. The bot token is an
 * app-wide static credential read from `config('services.telegram')`.
 * Failures bubble up as RuntimeException; the higher-level
 * TelegramNotifier is responsible for swallowing them so the orchestrator
 * is never broken by a Telegram outage.
 */
final class TelegramClient
{
    private const BASE_URL = 'https://api.telegram.org';

    public function sendMessage(int $chatId, string $text, ?string $parseMode = null): void
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];
        if ($parseMode !== null) {
            $payload['parse_mode'] = $parseMode;
        }

        $this->call('sendMessage', $payload);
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
     * Registers the command menu shown to users in Telegram clients.
     *
     * @param  list<array{command: string, description: string}>  $commands
     */
    public function setMyCommands(array $commands): void
    {
        $this->call('setMyCommands', ['commands' => $commands]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMe(): array
    {
        return $this->call('getMe', []);
    }

    /**
     * Long-polling fetch. Returns the raw list of `update` objects since
     * `offset`. `timeout` is the server-side wait (seconds) so the call
     * blocks until updates arrive or the timeout elapses.
     *
     * The HTTP client timeout is set to `timeout + 10` so the local cURL
     * read doesn't expire at the exact moment Telegram is about to flush
     * the response (which manifests as `cURL error 28: Operation timed
     * out after 30001 milliseconds`).
     *
     * @return list<array<string, mixed>>
     */
    public function getUpdates(int $offset, int $timeout = 30): array
    {
        $result = $this->call(
            method: 'getUpdates',
            payload: [
                'offset' => $offset,
                'timeout' => $timeout,
                'allowed_updates' => ['message'],
            ],
            httpTimeoutSeconds: $timeout + 10,
        );

        // Telegram returns `result` as a list, but call() is typed for an
        // associative array. Use array_values() to normalise.
        return array_values(array_filter($result, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $method, array $payload, ?int $httpTimeoutSeconds = null): array
    {
        $token = trim((string) config('services.telegram.bot_token', ''));
        if ($token === '') {
            throw new RuntimeException('Telegram bot token is not configured (services.telegram.bot_token).');
        }

        $url = self::BASE_URL.'/bot'.$token.'/'.$method;

        $request = Http::asJson()->acceptJson();
        if ($httpTimeoutSeconds !== null) {
            $request = $request->timeout($httpTimeoutSeconds);
        }
        $response = $request->post($url, $payload);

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

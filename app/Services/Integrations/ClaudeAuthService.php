<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Jobs\RunClaudeOauthLoginJob;
use App\Models\Integration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class ClaudeAuthService
{
    /**
     * Cache key prefix for OAuth session state. Job + controller share it.
     */
    public const CACHE_PREFIX = 'claude_oauth:';

    /**
     * Max total lifetime of an OAuth session, in seconds.
     */
    public const SESSION_TTL = 600;

    /**
     * Spawn a queued PTY job and return the session id used to poll status.
     */
    public function startOauthSession(): string
    {
        $sessionId = (string) Str::uuid();

        Cache::put(self::CACHE_PREFIX.$sessionId, [
            'status' => 'starting',
            'url' => null,
            'error' => null,
        ], self::SESSION_TTL);

        RunClaudeOauthLoginJob::dispatch($sessionId);

        return $sessionId;
    }

    /**
     * Submit an OAuth code the user pasted back from the browser.
     *
     * The running job polls the `:code` key and forwards it to the
     * claude CLI stdin.
     */
    public function submitCode(string $sessionId, string $code): void
    {
        Cache::put(self::CACHE_PREFIX.$sessionId.':code', $code, self::SESSION_TTL);
    }

    /**
     * Cancel a session by signalling the worker via cache.
     */
    public function cancelSession(string $sessionId): void
    {
        Cache::put(self::CACHE_PREFIX.$sessionId.':cancel', true, self::SESSION_TTL);
    }

    /**
     * @return array{status: string, url: ?string, error: ?string, integration_id?: int}
     */
    public function getSessionStatus(string $sessionId): array
    {
        /** @var array{status: string, url: ?string, error: ?string, integration_id?: int}|null $state */
        $state = Cache::get(self::CACHE_PREFIX.$sessionId);

        return $state ?? [
            'status' => 'unknown',
            'url' => null,
            'error' => 'Session not found or expired.',
        ];
    }

    /**
     * Persist a directly-pasted API token (Anthropic API mode).
     */
    public function saveApiToken(string $token, ?string $label): Integration
    {
        return Integration::create([
            'provider' => 'claude',
            'mode' => 'api_token',
            'label' => $label,
            'token' => $token,
            'status' => 'authorized',
            'meta' => [
                'note' => 'Set ANTHROPIC_API_KEY env var to consume this token.',
            ],
        ]);
    }

    /**
     * Persist a manually-pasted subscription credential (e.g. credentials.json
     * blob or raw access_token) without driving the interactive flow.
     */
    public function saveManualSubscriptionToken(string $token, ?string $label): Integration
    {
        $meta = ['source' => 'manual_paste'];

        $decoded = json_decode($token, true);
        if (is_array($decoded) && isset($decoded['expiresAt'])) {
            $meta['expires_at'] = $decoded['expiresAt'];
        }

        return Integration::create([
            'provider' => 'claude',
            'mode' => 'subscription',
            'label' => $label,
            'token' => $token,
            'status' => 'authorized',
            'meta' => $meta,
        ]);
    }

    /**
     * Extract the first claude.ai OAuth URL from a stream of CLI output.
     *
     * Public + static so it can be unit-tested without a live process.
     */
    public static function extractOauthUrl(string $output): ?string
    {
        if (preg_match('#https://(?:claude\.ai|console\.anthropic\.com)/[^\s\'"]+#i', $output, $m) === 1) {
            return $m[0];
        }

        return null;
    }
}

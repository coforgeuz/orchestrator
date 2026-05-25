<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Models\Integration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ClaudeAuthService
{
    public const CACHE_PREFIX = 'claude_oauth:';

    public const SESSION_TTL = 600;

    public function startOauthSession(): string
    {
        $sessionId = (string) Str::uuid();

        Cache::put(self::CACHE_PREFIX.$sessionId, [
            'status' => 'starting',
            'url' => null,
            'error' => null,
        ], self::SESSION_TTL);

        self::log("session {$sessionId} starting");

        // Short-circuit: if the host already has logged-in claude credentials,
        // persist them directly without spawning anything.
        $existing = $this->persistExistingCredentialsIfPresent($sessionId);
        if ($existing !== null) {
            Cache::put(self::CACHE_PREFIX.$sessionId, [
                'status' => 'completed',
                'url' => null,
                'error' => null,
                'integration_id' => $existing->id,
            ], self::SESSION_TTL);
            self::log("session {$sessionId} short-circuited: existing credentials at ~/.claude/.credentials.json (integration #{$existing->id})");

            return $sessionId;
        }

        $this->spawnBackgroundWorker($sessionId);

        return $sessionId;
    }

    public function submitCode(string $sessionId, string $code): void
    {
        Cache::put(self::CACHE_PREFIX.$sessionId.':code', $code, self::SESSION_TTL);
        self::log("session {$sessionId}: code submitted");
    }

    public function cancelSession(string $sessionId): void
    {
        Cache::put(self::CACHE_PREFIX.$sessionId.':cancel', true, self::SESSION_TTL);
        self::log("session {$sessionId}: cancel requested");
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

    public function saveApiToken(string $token, ?string $label): Integration
    {
        return Integration::create([
            'provider' => 'claude',
            'mode' => 'api_token',
            'label' => $label,
            'token' => $token,
            'status' => 'authorized',
            'meta' => ['note' => 'Set ANTHROPIC_API_KEY env var to consume this token.'],
        ]);
    }

    public function saveManualSubscriptionToken(string $token, ?string $label): Integration
    {
        return Integration::create([
            'provider' => 'claude',
            'mode' => 'subscription',
            'label' => $label,
            'token' => $token,
            'status' => 'authorized',
            'meta' => ['source' => 'manual_paste'],
        ]);
    }

    public static function extractOauthUrl(string $output): ?string
    {
        if (preg_match('#https://(?:claude\.ai|console\.anthropic\.com)/[^\s\'"]+#i', $output, $m) === 1) {
            return $m[0];
        }

        return null;
    }

    /**
     * Append a structured line to storage/logs/claude-oauth.log. Public + static
     * so the background job/command can call it without instantiating the service.
     */
    public static function log(string $message): void
    {
        $line = '['.now()->toIso8601String().'] '.$message.PHP_EOL;
        $path = storage_path('logs/claude-oauth.log');
        @file_put_contents($path, $line, FILE_APPEND);
        // Also send through the default channel so it shows up in `pail`.
        Log::info('[claude-oauth] '.$message);
    }

    /**
     * Resolve a PHP **CLI** binary. PHP_BINARY under php-fpm points to the
     * fpm binary which can't run artisan, so we fall back to a sibling `php`
     * symlink, then to `command -v php`.
     */
    private function resolveCliPhp(): string
    {
        $candidate = (string) (PHP_BINARY ?: '');
        if ($candidate !== '' && ! str_contains(basename($candidate), 'fpm')) {
            return $candidate;
        }

        if ($candidate !== '') {
            $sibling = dirname($candidate).'/php';
            if (is_executable($sibling)) {
                return $sibling;
            }
        }

        $shell = trim((string) @shell_exec('command -v php 2>/dev/null'));
        if ($shell !== '' && is_executable($shell)) {
            return $shell;
        }

        return 'php';
    }

    private function persistExistingCredentialsIfPresent(string $sessionId): ?Integration
    {
        $home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?? '');
        if ($home === '') {
            return null;
        }

        $credsPath = rtrim($home, '/').'/.claude/.credentials.json';
        if (! is_readable($credsPath)) {
            return null;
        }

        $contents = (string) file_get_contents($credsPath);
        if ($contents === '') {
            return null;
        }

        $meta = ['source' => 'host_credentials_reused', 'session_id' => $sessionId];
        $decoded = json_decode($contents, true);
        if (is_array($decoded) && isset($decoded['expiresAt'])) {
            $meta['expires_at'] = $decoded['expiresAt'];
        }

        return Integration::create([
            'provider' => 'claude',
            'mode' => 'subscription',
            'label' => 'claude-host-'.now()->format('Y-m-d-His'),
            'token' => $contents,
            'status' => 'authorized',
            'oauth_session_id' => $sessionId,
            'meta' => $meta,
        ]);
    }

    private function spawnBackgroundWorker(string $sessionId): void
    {
        $php = $this->resolveCliPhp();
        $artisan = base_path('artisan');
        $logPath = storage_path('logs/claude-oauth.log');

        // Double-fork via a subshell + redirect ALL three std streams so the
        // child fully detaches from the PHP request and exec() returns
        // immediately. Without `< /dev/null` exec() inherits stdin from the
        // FPM worker and blocks waiting on the child's stdin to close.
        $cmd = sprintf(
            '( %s %s integrations:claude-oauth %s < /dev/null >> %s 2>&1 & )',
            escapeshellarg($php),
            escapeshellarg($artisan),
            escapeshellarg($sessionId),
            escapeshellarg($logPath),
        );

        self::log("session {$sessionId}: spawning background worker: {$cmd}");

        // Run via /bin/sh -c so the subshell parens are interpreted, then
        // disown by closing all PHP-side pipes.
        $process = @proc_open(
            ['/bin/sh', '-c', $cmd],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']],
            $pipes,
        );
        if (is_resource($process)) {
            proc_close($process);
        }
    }
}

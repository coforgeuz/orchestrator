<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Integration;
use App\Services\Integrations\ClaudeAuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class RunClaudeOauthLoginJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 360;

    public function __construct(public string $sessionId) {}

    public function handle(): void
    {
        $binary = (string) config('integrations.claude_binary', 'claude');
        $cacheKey = ClaudeAuthService::CACHE_PREFIX.$this->sessionId;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open([$binary, '/login'], $descriptors, $pipes);

        if (! is_resource($process)) {
            $this->putState([
                'status' => 'failed',
                'url' => null,
                'error' => "Could not start `{$binary}` binary. Is it installed and on PATH?",
            ]);

            return;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buffer = '';
        $deadline = time() + ClaudeAuthService::SESSION_TTL;
        $codeSent = false;
        $url = null;

        $this->putState([
            'status' => 'awaiting_url',
            'url' => null,
            'error' => null,
        ]);

        try {
            while (true) {
                if (time() > $deadline) {
                    $this->putState([
                        'status' => 'failed',
                        'url' => $url,
                        'error' => 'OAuth session timed out after '.ClaudeAuthService::SESSION_TTL.'s.',
                    ]);
                    break;
                }

                if (Cache::pull($cacheKey.':cancel') === true) {
                    $this->putState([
                        'status' => 'failed',
                        'url' => $url,
                        'error' => 'Cancelled by user.',
                    ]);
                    break;
                }

                $chunk = (string) (stream_get_contents($pipes[1]) ?: '');
                $err = (string) (stream_get_contents($pipes[2]) ?: '');
                $buffer .= $chunk.$err;

                if ($url === null) {
                    $found = ClaudeAuthService::extractOauthUrl($buffer);
                    if ($found !== null) {
                        $url = $found;
                        $this->putState([
                            'status' => 'awaiting_code',
                            'url' => $url,
                            'error' => null,
                        ]);
                    }
                }

                if (! $codeSent) {
                    $code = Cache::pull($cacheKey.':code');
                    if (is_string($code) && $code !== '') {
                        fwrite($pipes[0], $code."\n");
                        fflush($pipes[0]);
                        $codeSent = true;
                    }
                }

                $status = proc_get_status($process);
                if (! $status['running']) {
                    break;
                }

                usleep(200_000);
            }

            // Drain any remaining output.
            $buffer .= (string) (stream_get_contents($pipes[1]) ?: '');
            $buffer .= (string) (stream_get_contents($pipes[2]) ?: '');

            foreach ($pipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }

            $exit = proc_close($process);

            if ($codeSent && $exit === 0) {
                $integration = $this->persistFromCredentialsFile();
                $this->putState([
                    'status' => 'completed',
                    'url' => $url,
                    'error' => null,
                    'integration_id' => $integration?->id,
                ]);
            } else {
                $current = Cache::get($cacheKey);
                if (! is_array($current) || ($current['status'] ?? null) !== 'failed') {
                    $this->putState([
                        'status' => 'failed',
                        'url' => $url,
                        'error' => 'claude exited with code '.$exit.'. Last output: '.mb_substr($buffer, -300),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('claude oauth job failed', ['session' => $this->sessionId, 'error' => $e->getMessage()]);
            $this->putState([
                'status' => 'failed',
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array{status: string, url: ?string, error: ?string, integration_id?: int|null}  $state
     */
    private function putState(array $state): void
    {
        Cache::put(
            ClaudeAuthService::CACHE_PREFIX.$this->sessionId,
            $state,
            ClaudeAuthService::SESSION_TTL,
        );
    }

    private function persistFromCredentialsFile(): ?Integration
    {
        $path = $_SERVER['HOME'] ?? getenv('HOME');
        if (! is_string($path) || $path === '') {
            return null;
        }

        $credsPath = rtrim($path, '/').'/.claude/.credentials.json';
        if (! is_readable($credsPath)) {
            return null;
        }

        $contents = (string) file_get_contents($credsPath);
        $decoded = json_decode($contents, true);
        $meta = ['source' => 'oauth', 'session_id' => $this->sessionId];
        if (is_array($decoded) && isset($decoded['expiresAt'])) {
            $meta['expires_at'] = $decoded['expiresAt'];
        }

        return Integration::create([
            'provider' => 'claude',
            'mode' => 'subscription',
            'label' => 'claude-oauth-'.now()->format('Y-m-d-His'),
            'token' => $contents,
            'status' => 'authorized',
            'oauth_session_id' => $this->sessionId,
            'meta' => $meta,
        ]);
    }
}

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

final class RunClaudeOauthLoginJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 600;

    public function __construct(public string $sessionId) {}

    public function handle(): void
    {
        ClaudeAuthService::log("job {$this->sessionId}: starting handle()");

        $configured = (string) config('integrations.claude_binary', 'claude');
        $binary = $this->resolveBinary($configured);
        if ($binary === null) {
            $this->fail("Could not find `{$configured}` on PATH. Set CLAUDE_BINARY to an absolute path.");

            return;
        }
        ClaudeAuthService::log("job {$this->sessionId}: resolved binary={$binary}");

        $expect = $this->resolveExpectBinary();
        if ($expect === null) {
            $this->fail('`expect` binary not found. Install with `brew install expect`.');

            return;
        }
        ClaudeAuthService::log("job {$this->sessionId}: resolved expect={$expect}");

        $scriptPath = $this->writeExpectScript($binary);
        $rawLogPath = storage_path('logs/claude-oauth-'.$this->sessionId.'.raw');
        ClaudeAuthService::log("job {$this->sessionId}: wrote expect script to {$scriptPath}");

        $process = @proc_open(
            [$expect, '-f', $scriptPath],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $this->subprocessEnv(),
        );

        if (! is_resource($process)) {
            $this->fail('proc_open failed to start expect.');

            return;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $cacheKey = ClaudeAuthService::CACHE_PREFIX.$this->sessionId;
        $url = null;
        $token = null;
        $codeSent = false;
        $deadline = time() + ClaudeAuthService::SESSION_TTL;

        $this->putState(['status' => 'awaiting_url', 'url' => null, 'error' => null]);

        $succeeded = false;

        try {
            while (true) {
                if (time() > $deadline) {
                    $this->putState(['status' => 'failed', 'url' => $url, 'error' => 'Timed out after '.ClaudeAuthService::SESSION_TTL.'s.']);
                    break;
                }
                if (Cache::pull($cacheKey.':cancel') === true) {
                    $this->putState(['status' => 'failed', 'url' => $url, 'error' => 'Cancelled by user.']);
                    break;
                }

                $chunk = (string) (stream_get_contents($pipes[1]) ?: '');
                if ($chunk !== '') {
                    foreach (preg_split('/\r?\n/', $chunk) ?: [] as $line) {
                        $line = trim($line);
                        if ($line === '') {
                            continue;
                        }
                        ClaudeAuthService::log("job {$this->sessionId}: expect> {$line}");

                        if ($url === null && str_starts_with($line, 'OAUTH_URL=')) {
                            $url = substr($line, 10);
                            $this->putState(['status' => 'awaiting_code', 'url' => $url, 'error' => null]);
                        } elseif (str_starts_with($line, 'OAUTH_TOKEN=')) {
                            $token = substr($line, 12);
                            ClaudeAuthService::log("job {$this->sessionId}: captured token");
                        } elseif (str_starts_with($line, 'OAUTH_FAIL=')) {
                            $this->putState(['status' => 'failed', 'url' => $url, 'error' => substr($line, 11)]);
                            break 2;
                        } elseif ($line === 'OAUTH_DONE' && $token !== null) {
                            $integration = Integration::create([
                                'provider' => 'claude',
                                'mode' => 'api_token',
                                'label' => 'claude-setup-token-'.now()->format('Y-m-d-His'),
                                'token' => $token,
                                'status' => 'authorized',
                                'oauth_session_id' => $this->sessionId,
                                'meta' => ['source' => 'claude setup-token'],
                            ]);
                            $this->putState([
                                'status' => 'completed',
                                'url' => $url,
                                'error' => null,
                                'integration_id' => $integration->id,
                            ]);
                            $succeeded = true;
                            break 2;
                        }
                    }
                }

                if ($url !== null && ! $codeSent) {
                    $code = Cache::pull($cacheKey.':code');
                    if (is_string($code) && $code !== '') {
                        @fwrite($pipes[0], trim($code)."\n");
                        @fflush($pipes[0]);
                        $codeSent = true;
                        ClaudeAuthService::log("job {$this->sessionId}: sent code to expect stdin");
                    }
                }

                $status = proc_get_status($process);
                if (! $status['running']) {
                    break;
                }

                usleep(200_000);
            }

            $current = Cache::get($cacheKey);
            if (! $succeeded && (! is_array($current) || in_array($current['status'] ?? null, ['awaiting_url', 'awaiting_code'], true))) {
                $this->putState(['status' => 'failed', 'url' => $url, 'error' => 'subprocess exited without completing.']);
            }
        } catch (\Throwable $e) {
            ClaudeAuthService::log("job {$this->sessionId}: EXCEPTION ".$e->getMessage());
            $this->putState(['status' => 'failed', 'url' => $url, 'error' => $e->getMessage()]);
        } finally {
            foreach ($pipes as $p) {
                if (is_resource($p)) {
                    @fclose($p);
                }
            }
            if (is_resource($process)) {
                @proc_close($process);
            }
            @unlink($scriptPath);
            if ($succeeded) {
                @unlink($rawLogPath);
            }
            ClaudeAuthService::log("job {$this->sessionId}: cleanup done (raw kept=".($succeeded ? 'no' : 'yes').')');
        }
    }

    private function fail(string $error): void
    {
        ClaudeAuthService::log("job {$this->sessionId}: FAIL {$error}");
        $this->putState(['status' => 'failed', 'url' => null, 'error' => $error]);
    }

    /**
     * @param  array{status: string, url: ?string, error: ?string, integration_id?: int|null}  $state
     */
    private function putState(array $state): void
    {
        Cache::put(ClaudeAuthService::CACHE_PREFIX.$this->sessionId, $state, ClaudeAuthService::SESSION_TTL);
    }

    private function writeExpectScript(string $claudeBinary): string
    {
        $path = storage_path('app/claude-oauth-'.$this->sessionId.'.exp');
        $rawPath = storage_path('logs/claude-oauth-'.$this->sessionId.'.raw');
        $claudeQ = $this->tclQuote($claudeBinary);
        $rawPathQ = $this->tclQuote($rawPath);
        $script = <<<TCL
#!/usr/bin/expect -f
log_user 0
log_file -a {$rawPathQ}
set timeout 300
set stty_init {rows 40 cols 1000}

spawn -noecho {$claudeQ} setup-token

# setup-token prints an OAuth URL, waits for code, then prints sk-ant-...
# Ink wraps the URL across lines + inserts ANSI cursor escapes inside it,
# so we match permissively then strip control bytes + whitespace.
expect {
    -re {(https://[^\\r\\n]{20,})} {
        set raw \$expect_out(1,string)
        regsub -all {\\x1b\\[[0-9;?]*[A-Za-z]} \$raw "" cleaned
        regsub -all {\\s+} \$cleaned "" url
        puts "OAUTH_URL=\$url"
        flush stdout
    }
    timeout { puts "OAUTH_FAIL=no OAuth URL from setup-token"; exit 1 }
}

# Read auth code from our stdin.
set code ""
while {\$code eq ""} {
    if {[gets stdin line] < 0} {
        if {[eof stdin]} { puts "OAUTH_FAIL=stdin closed before code arrived"; exit 1 }
        continue
    }
    set code [string trim \$line]
}

# The claude CLI uses Ink (React for terminals) with bracketed-paste mode
# enabled. Sending raw chars is interpreted as keystrokes — the paste field
# only commits on a real paste sequence. Frame the code with ESC[200~...
# ESC[201~ so Ink fires its paste handler, then press Enter to submit.
send -- "\\033\\[200~"
send -- "\$code"
send -- "\\033\\[201~"
sleep 0.3
send -- "\\r"

# Wait for the final sk-ant-... token. Output is wrapped with ANSI escapes
# and may be broken across lines by Ink, so capture a generous buffer
# starting at "sk-ant-" then strip control bytes + whitespace before the
# final strict match.
set timeout 120
expect {
    -re {sk-ant-[^\r\n]*} {
        set raw \$expect_out(0,string)
        regsub -all {\\x1b\\[[0-9;?]*[A-Za-z]} \$raw "" cleaned
        regsub -all {\\s+} \$cleaned "" compact
        if {[regexp {(sk-ant-[A-Za-z0-9_-]{20,})} \$compact -> token]} {
            puts "OAUTH_TOKEN=\$token"
            puts "OAUTH_DONE"
            flush stdout
        } else {
            puts "OAUTH_FAIL=token line matched but no sk-ant token after ANSI cleanup: \$compact"
            exit 1
        }
    }
    -re {(?i)(invalid|error|denied|expired)} {
        set raw \$expect_out(0,string)
        regsub -all {\\x1b\\[[0-9;?]*[A-Za-z]} \$raw "" cleaned
        puts "OAUTH_FAIL=claude reported error after code submit: \$cleaned"
        exit 1
    }
    timeout { puts "OAUTH_FAIL=no sk-ant-... token after code submit (120s)"; exit 1 }
}
sleep 1
TCL;

        file_put_contents($path, $script);
        chmod($path, 0700);

        return $path;
    }

    private function tclQuote(string $s): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $s).'"';
    }

    private function resolveBinary(string $configured): ?string
    {
        if ($configured !== '' && str_contains($configured, '/') && is_executable($configured)) {
            return $configured;
        }
        $name = $configured === '' ? 'claude' : $configured;
        $shell = trim((string) @shell_exec('command -v '.escapeshellarg($name).' 2>/dev/null'));
        if ($shell !== '' && is_executable($shell)) {
            return $shell;
        }
        $home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?? '');
        foreach (array_filter([
            $home !== '' ? rtrim($home, '/').'/.local/bin/'.$name : null,
            '/opt/homebrew/bin/'.$name,
            '/usr/local/bin/'.$name,
            '/usr/bin/'.$name,
        ]) as $p) {
            if (is_executable($p)) {
                return $p;
            }
        }

        return null;
    }

    private function resolveExpectBinary(): ?string
    {
        foreach (['/usr/bin/expect', '/opt/homebrew/bin/expect', '/usr/local/bin/expect'] as $p) {
            if (is_executable($p)) {
                return $p;
            }
        }
        $shell = trim((string) @shell_exec('command -v expect 2>/dev/null'));

        return $shell !== '' && is_executable($shell) ? $shell : null;
    }

    /**
     * @return array<string, string>
     */
    private function subprocessEnv(): array
    {
        $home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?? '');
        $path = (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
        foreach (array_filter([
            $home !== '' ? rtrim($home, '/').'/.local/bin' : null,
            '/opt/homebrew/bin',
            '/usr/local/bin',
        ]) as $p) {
            if (! str_contains($path, $p)) {
                $path = $p.':'.$path;
            }
        }
        $env = [
            'PATH' => $path,
            'TERM' => (string) (getenv('TERM') ?: 'xterm-256color'),
            // Best-effort flags to stop the claude CLI from auto-opening the
            // user's browser. We open the URL ourselves from the admin UI;
            // the CLI launching `open <url>` on macOS causes a second redirect.
            'BROWSER' => 'true',
            'CI' => 'true',
            'NO_BROWSER' => '1',
            'CLAUDE_NO_BROWSER' => '1',
        ];
        if ($home !== '') {
            $env['HOME'] = $home;
        }

        $env['PATH'] = $this->prependOpenStubDir($env['PATH']);

        return $env;
    }

    /**
     * macOS's `open` and Linux's `xdg-open` ignore $BROWSER. To stop the
     * claude CLI from launching the user's browser, prepend a tmp dir
     * containing no-op stubs for those commands to $PATH.
     */
    private function prependOpenStubDir(string $path): string
    {
        $dir = storage_path('app/claude-oauth-stubs');
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        foreach (['open', 'xdg-open', 'gnome-open', 'kde-open'] as $name) {
            $stub = $dir.'/'.$name;
            if (! is_file($stub)) {
                file_put_contents($stub, "#!/bin/sh\nexit 0\n");
                chmod($stub, 0755);
            }
        }

        return $dir.':'.$path;
    }
}

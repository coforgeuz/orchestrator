<?php

declare(strict_types=1);

namespace App\Support\ProcessControl;

use App\Support\Settings;
use Throwable;

/**
 * Dev-mode runner: spawns `php artisan …` as a detached background
 * process, writes the PID to storage/app/pids/{service}.pid, and judges
 * liveness by signalling 0 to that PID. Output is appended to
 * storage/logs/{service}.log so the operator can `tail -f` if needed.
 *
 * This is intentionally simple — there's no auto-restart, no log rotation,
 * no resource limits. Use a real supervisor in production.
 */
final class DevProcessControl implements ProcessControl
{
    private const COMMANDS = [
        'poller' => ['task:poll'],
        'queue'  => ['queue:work', '--tries=3', '--timeout=1800'],
    ];

    private string $pidDir;
    private string $logDir;

    public function __construct()
    {
        $this->pidDir = storage_path('app/pids');
        $this->logDir = storage_path('logs');
        if (! is_dir($this->pidDir)) {
            @mkdir($this->pidDir, 0755, true);
        }
    }

    public function mode(): string
    {
        return 'dev';
    }

    public function source(): string
    {
        return $this->pidDir;
    }

    public function start(string $service): array
    {
        if (! isset(self::COMMANDS[$service])) {
            return ['ok' => false, 'message' => "Unknown service '{$service}'."];
        }

        $current = $this->status($service);
        if ($current['running']) {
            return ['ok' => false, 'message' => "{$service} already running ({$current['detail']})."];
        }

        $php     = $this->phpBinary();
        $artisan = base_path('artisan');
        $log     = $this->logDir . "/{$service}.log";
        $args    = self::COMMANDS[$service];

        $argString = implode(' ', array_map('escapeshellarg', $args));
        // nohup keeps the child alive when the spawning shell exits;
        // setsid (when available) additionally puts the child in its own
        // session so it can't be killed by terminal signals.
        $nohup  = $this->whichBinary('nohup');
        $setsid = $this->whichBinary('setsid');
        $prefix = '';
        if ($setsid !== null) $prefix .= escapeshellcmd($setsid) . ' ';
        if ($nohup !== null)  $prefix .= escapeshellcmd($nohup)  . ' ';

        $cmd = sprintf(
            '%s%s %s %s >> %s 2>&1 < /dev/null & echo $!',
            $prefix,
            escapeshellarg($php),
            escapeshellarg($artisan),
            $argString,
            escapeshellarg($log),
        );

        // Refuse to spawn if our php resolution is still pointing at
        // php-fpm / php-cgi — running artisan through them just prints
        // their help screen and the worker dies immediately.
        if ($this->looksLikeCgiSapi($php)) {
            return [
                'ok' => false,
                'message' => "Refusing to spawn {$service}: detected php binary `{$php}` looks like a non-CLI SAPI. "
                    . "Set the `dev_php_binary` setting to the absolute path of your CLI php (e.g. /opt/homebrew/bin/php).",
            ];
        }

        $pid = (int) trim((string) shell_exec($cmd));
        if ($pid <= 0) {
            return ['ok' => false, 'message' => "Failed to spawn {$service} (shell returned no pid)."];
        }

        // Verify the child actually stayed up. If it died inside 300ms it
        // almost certainly hit a fatal at startup — surface the tail of
        // its log so the operator doesn't have to ssh in to debug.
        usleep(300_000);
        if (! $this->processIsAlive($pid)) {
            $confirmed = $this->findRunningPids($service);
            if ($confirmed !== []) {
                $pid = reset($confirmed);
            } else {
                $tail = $this->tailLog($log, 12);
                $msg = "{$service} failed to stay up (php=`{$php}`). Log tail:\n" . $tail;
                return ['ok' => false, 'message' => $msg];
            }
        }

        $this->writePid($service, $pid);
        return ['ok' => true, 'message' => "{$service} started (pid {$pid}, php={$php})."];
    }

    private function looksLikeCgiSapi(string $bin): bool
    {
        $lc = strtolower($bin);
        return str_contains($lc, 'fpm') || str_contains($lc, 'apache') || str_contains($lc, 'cgi');
    }

    public function phpBinary(): string
    {
        // 1. Operator override always wins.
        $override = trim(Settings::string('dev_php_binary', ''));
        if ($override !== '' && is_executable($override)) {
            return $override;
        }

        // 2. If PHP_BINARY *looks* like a CLI php, trust it.
        $binLc = strtolower(PHP_BINARY);
        $isCgiSapi = str_contains($binLc, 'fpm') || str_contains($binLc, 'apache') || str_contains($binLc, 'cgi');
        if (! $isCgiSapi) {
            return PHP_BINARY;
        }

        // 3. Look for a sibling CLI binary next to php-fpm — e.g. when
        //    PHP_BINARY=/opt/homebrew/sbin/php-fpm there's usually
        //    /opt/homebrew/bin/php (and Homebrew also has /opt/homebrew/opt/php@8.3/bin/php).
        $name = basename(PHP_BINARY);
        $dir  = dirname(PHP_BINARY);
        $stripped = preg_replace('/-?fpm[\d.]*$|-?cgi[\d.]*$|-?apache[\d.]*$/i', '', $name) ?? $name;

        $siblings = [
            $dir . '/php',
            $dir . '/' . $stripped,
            // sbin → bin (common on Debian, Homebrew)
            preg_replace('#/sbin(/|$)#', '/bin$1', $dir) . '/php',
            preg_replace('#/sbin(/|$)#', '/bin$1', $dir) . '/' . $stripped,
        ];

        foreach ($siblings as $candidate) {
            if ($candidate && $candidate !== PHP_BINARY && is_executable($candidate)) {
                return $candidate;
            }
        }

        // 4. Common system / Homebrew / Herd paths.
        $home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?: '');
        $static = [
            '/opt/homebrew/bin/php',
            '/usr/local/bin/php',
            '/usr/bin/php',
            '/bin/php',
        ];
        foreach (glob('/opt/homebrew/opt/php*/bin/php') ?: [] as $p) $static[] = $p;
        foreach (glob('/usr/local/opt/php*/bin/php')   ?: [] as $p) $static[] = $p;
        if ($home !== '') {
            // Laravel Herd on macOS keeps CLI binaries under ~/Library/Application Support/Herd/bin/.
            foreach (glob($home . '/Library/Application Support/Herd/bin/php*') ?: [] as $p) {
                if (! str_contains(strtolower($p), 'fpm')) $static[] = $p;
            }
        }
        foreach ($static as $candidate) {
            if (is_executable($candidate)) return $candidate;
        }

        // 5. Fall back to whatever `command -v php` resolves to.
        $found = $this->whichBinary('php');
        if ($found !== null && is_executable($found)) {
            return $found;
        }

        return PHP_BINARY;
    }

    private function tailLog(string $path, int $lines): string
    {
        if (! is_file($path)) return '(log not found)';
        $tail = (string) @shell_exec('tail -n ' . (int) $lines . ' ' . escapeshellarg($path) . ' 2>/dev/null');
        return $tail !== '' ? trim($tail) : '(log empty)';
    }

    public function stop(string $service): array
    {
        // Collect every candidate PID — our pid file plus any matching
        // commandline that pgrep can find — so a stop reliably tears down
        // even a process spawned outside the UI.
        $pids = array_unique(array_filter([
            $this->readPid($service),
            ...$this->findRunningPids($service),
        ]));

        if ($pids === []) {
            $this->clearPid($service);
            return ['ok' => false, 'message' => "{$service} is not running."];
        }

        foreach ($pids as $pid) {
            if (! $this->processIsAlive($pid)) continue;
            $this->signal($pid, defined('SIGTERM') ? SIGTERM : 15);
        }
        for ($i = 0; $i < 10; $i++) {
            usleep(100_000);
            if (! $this->anyAlive($pids)) break;
        }
        foreach ($pids as $pid) {
            if ($this->processIsAlive($pid)) {
                $this->signal($pid, defined('SIGKILL') ? SIGKILL : 9);
            }
        }
        $this->clearPid($service);
        return ['ok' => true, 'message' => "{$service} stopped (pids: " . implode(', ', $pids) . ')'];
    }

    public function restart(string $service): array
    {
        $this->stop($service);
        usleep(500_000);
        return $this->start($service);
    }

    public function status(string $service): array
    {
        // pgrep is the source of truth — looking up the actual command
        // line is more reliable than trusting a pid file that might be
        // out of date or have been cleared by a flaky concurrent request.
        $external = $this->findRunningPids($service);
        if ($external !== []) {
            $pid = reset($external);
            if ($this->readPid($service) !== $pid) {
                $this->writePid($service, $pid);
            }
            $note = count($external) > 1 ? ' (+' . (count($external) - 1) . ')' : '';
            return ['running' => true, 'detail' => "pid {$pid}{$note}"];
        }

        // pgrep didn't see anything, but the pid file may still point at
        // a live process whose command line pgrep can't introspect (e.g.
        // permissions). Fall back to direct PID check before declaring
        // the service down.
        $filePid = $this->readPid($service);
        if ($filePid !== null && $this->processIsAlive($filePid)) {
            return ['running' => true, 'detail' => "pid {$filePid}"];
        }

        // Critical: never clear the pid file from a read-only status
        // check. Only `stop()` is allowed to clear it. Otherwise a single
        // false-negative (e.g. transient pgrep failure under load) would
        // wipe live state and break subsequent stops.
        return ['running' => false, 'detail' => 'not running'];
    }

    private function pidFile(string $service): string
    {
        return $this->pidDir . "/{$service}.pid";
    }

    private function readPid(string $service): ?int
    {
        $file = $this->pidFile($service);
        if (! is_file($file)) return null;
        $pid = (int) trim((string) @file_get_contents($file));
        return $pid > 0 ? $pid : null;
    }

    private function writePid(string $service, int $pid): void
    {
        @file_put_contents($this->pidFile($service), (string) $pid);
    }

    private function clearPid(string $service): void
    {
        @unlink($this->pidFile($service));
    }

    private function processIsAlive(int $pid): bool
    {
        if ($pid <= 0) return false;
        if (function_exists('posix_kill')) {
            // posix_kill(pid, 0) returns true if the process exists AND we
            // have permission to signal it. EPERM (different uid) is also
            // proof-of-life, so accept that explicitly.
            if (@posix_kill($pid, 0)) return true;
            if (function_exists('posix_get_last_error') && posix_get_last_error() === 1) {
                return true;
            }
            return false;
        }
        // Linux fallback. macOS/Windows without posix lose graceful detection.
        if (is_dir("/proc/{$pid}")) return true;
        $out = trim((string) @shell_exec('ps -p ' . (int) $pid . ' -o pid= 2>/dev/null'));
        return $out !== '';
    }

    private function anyAlive(array $pids): bool
    {
        foreach ($pids as $pid) {
            if ($this->processIsAlive($pid)) return true;
        }
        return false;
    }

    /**
     * @return int[]
     */
    private function findRunningPids(string $service): array
    {
        $cmd = self::COMMANDS[$service][0] ?? null;
        if ($cmd === null) return [];

        // Match by *this project's* artisan path so we don't pick up
        // sibling ai-team installs running on the same host.
        $needle = base_path('artisan') . ' ' . $cmd;
        $self   = (int) getmypid();

        // ps walks every process and prints pid + full command line.
        // We grep for our specific needle. Works the same on macOS and
        // Linux — pgrep's -f flag has subtle BSD/GNU divergence so we
        // skip it here and use ps directly.
        $shell = 'ps -axo pid=,command= 2>/dev/null';
        $out   = (string) @shell_exec($shell);

        $pids = [];
        foreach (preg_split('/\R/', trim($out)) as $line) {
            if ($line === '') continue;
            if (! str_contains($line, $needle)) continue;
            $line = ltrim($line);
            $space = strpos($line, ' ');
            if ($space === false) continue;
            $pid = (int) substr($line, 0, $space);
            if ($pid > 0 && $pid !== $self && $this->processIsAlive($pid)) {
                $pids[] = $pid;
            }
        }
        return array_values(array_unique($pids));
    }

    private function signal(int $pid, int $sig): void
    {
        try {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, $sig);
                return;
            }
            // Best-effort fallback.
            shell_exec('kill -' . (int) $sig . ' ' . (int) $pid . ' 2>/dev/null');
        } catch (Throwable) {
            // ignored
        }
    }

    private function whichBinary(string $name): ?string
    {
        $found = trim((string) @shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
        return $found !== '' ? $found : null;
    }
}

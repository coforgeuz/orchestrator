<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Ephemeral live output buffer for a running agent's CLI stdout/stderr.
 *
 * Used by the realtime "show live output" UI on the run page: while an
 * agent CLI process is running, the worker appends each stdout/stderr
 * chunk into a cache key keyed by TaskRun id. The UI polls a JSON endpoint
 * that reads the cache; once the agent finishes, the worker calls clear()
 * and the buffer disappears (final output is stored separately on the
 * TaskRun row, so nothing is lost).
 *
 * Buffer is capped to keep a misbehaving agent (think: tight printf loop)
 * from filling the cache. TTL guards against abandoned keys when a worker
 * dies mid-run without reaching the clear() call.
 */
final class LiveAgentOutput
{
    /** Bytes — anything beyond this is dropped from the head of the buffer. */
    private const MAX_BYTES = 65_536;

    /** Seconds — long enough to cover a max-timeout job + a polling tail. */
    private const TTL_SECONDS = 7200;

    public static function append(int $taskRunId, string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        $clean = self::stripTerminalNoise($chunk);
        if ($clean === '') {
            return;
        }

        $key = self::key($taskRunId);
        $current = (string) Cache::get($key, '');
        $next = $current.$clean;

        if (strlen($next) > self::MAX_BYTES) {
            $next = substr($next, -self::MAX_BYTES);
        }

        Cache::put($key, $next, self::TTL_SECONDS);
    }

    /**
     * CLIs in PTY mode (claude in particular) render an interactive TUI:
     * colors, cursor moves, status spinners, terminal-title bells. None of
     * that is useful in a browser <pre> tag and it dwarfs the actual text
     * in the buffer. Strip:
     *  - CSI sequences (ESC [ … final-byte) — colors, cursor positioning
     *  - OSC sequences (ESC ] … BEL or ESC \) — terminal title updates
     *  - Other simple ESC sequences (ESC = single-byte)
     *  - Bare carriage returns used for in-place updates (the spinner)
     * Preserve newlines and tabs so multi-line output stays readable.
     */
    private static function stripTerminalNoise(string $s): string
    {
        // OSC: ESC ] … (BEL | ESC \) — terminal-title updates etc.
        $s = preg_replace('/\x1B\][^\x07\x1B]*(?:\x07|\x1B\\\\)/', '', $s) ?? $s;
        // CUF (Cursor Forward): \x1B[<n>C — claude positions columns with
        // this instead of emitting spaces. Expand to n spaces so the
        // layout survives stripping ("meta name" stays separated, doesn't
        // collide into "metaname"). Default 1 when n is missing. Cap to
        // keep a runaway escape from blowing up the buffer.
        $s = preg_replace_callback(
            '/\x1B\[(\d*)C/',
            static function (array $m): string {
                $n = $m[1] === '' ? 1 : (int) $m[1];
                if ($n < 0) {
                    $n = 0;
                }
                if ($n > 200) {
                    $n = 200;
                }

                return str_repeat(' ', $n);
            },
            $s,
        ) ?? $s;
        // Remaining CSI: ESC [ params final
        $s = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $s) ?? $s;
        // Other 2-byte ESC sequences (ESC + single byte in @-_)
        $s = preg_replace('/\x1B[@-Z\\\\-_]/', '', $s) ?? $s;
        // BEL (terminal-title terminator we may have missed) and remaining ESCs.
        $s = str_replace(["\x07", "\x1B"], '', $s);
        // Approximate carriage-return semantics: a bare \r means "go to start
        // of line". A typical PTY-rendered spinner emits "tick\rtock\rtack…"
        // and we want only the latest segment to survive. Process line by
        // line (split on \n, normalising \r\n first), keeping only the
        // text after the last bare \r on each.
        $s = str_replace("\r\n", "\n", $s);
        $lines = explode("\n", $s);
        foreach ($lines as $i => $line) {
            if (str_contains($line, "\r")) {
                $segments = explode("\r", $line);
                $lines[$i] = (string) end($segments);
            }
        }
        $s = implode("\n", $lines);

        return $s;
    }

    public static function get(int $taskRunId): ?string
    {
        $value = Cache::get(self::key($taskRunId));
        if ($value === null) {
            return null;
        }

        $s = (string) $value;

        // Multi-byte UTF-8 characters routinely straddle chunk boundaries,
        // so the buffer can hold an incomplete sequence. json_encode() then
        // 500s with "Malformed UTF-8". Coerce to valid UTF-8 (invalid bytes
        // become U+FFFD) on read — never on write — so a follow-up chunk
        // that completes a split sequence isn't corrupted in storage.
        $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');

        // Collapse long runs of blank lines that PTY redraws leave behind
        // — the panel shouldn't waste vertical space on whitespace.
        $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? $s;

        return $s;
    }

    public static function clear(int $taskRunId): void
    {
        Cache::forget(self::key($taskRunId));
    }

    private static function key(int $taskRunId): string
    {
        return "live-agent-output:{$taskRunId}";
    }
}

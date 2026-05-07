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
        if ($chunk === '') return;

        $key = self::key($taskRunId);
        $current = (string) Cache::get($key, '');
        $next = $current . $chunk;

        if (strlen($next) > self::MAX_BYTES) {
            $next = substr($next, -self::MAX_BYTES);
        }

        Cache::put($key, $next, self::TTL_SECONDS);
    }

    public static function get(int $taskRunId): ?string
    {
        $value = Cache::get(self::key($taskRunId));
        return $value === null ? null : (string) $value;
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

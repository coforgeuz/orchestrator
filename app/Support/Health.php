<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AgentLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Reads liveness signals for the dashboard:
 *  - Poller — `task:poll` writes a heartbeat each tick into ai_settings.
 *    If the heartbeat is older than 3× the poll interval (or absent),
 *    we report the poller as down.
 *  - Queue — counts pending and failed jobs in the database queue, plus
 *    the most recent reserved job and the most recent agent activity
 *    log so the operator can see whether the worker is moving at all.
 */
final class Health
{
    public const STATE_OK       = 'ok';
    public const STATE_STALE    = 'stale';
    public const STATE_DOWN     = 'down';
    public const STATE_UNKNOWN  = 'unknown';
    public const STATE_DISABLED = 'disabled';

    public static function poller(): array
    {
        $interval = Settings::int('poll_interval', 5);
        $tickTs   = (int) Settings::get('poller_last_tick', 0);
        $errTs    = (int) Settings::get('poller_last_error_at', 0);
        $dispatched = (int) Settings::get('poller_last_dispatched', 0);

        $lastTick  = $tickTs > 0 ? Carbon::createFromTimestamp($tickTs) : null;
        $lastError = $errTs  > 0 ? Carbon::createFromTimestamp($errTs)  : null;

        // Allow up to 3× the configured interval (with a 30s floor) before
        // we declare the poller dead — accounts for slow tracker requests.
        $staleAfter = max(30, $interval * 3);

        if ($lastTick === null) {
            $state = self::STATE_DOWN;
            $message = 'Poller has never run on this database.';
        } elseif ($lastTick->diffInSeconds(now()) > $staleAfter) {
            $state = self::STATE_DOWN;
            $message = "No tick in {$lastTick->diffForHumans()}.";
        } else {
            $state = self::STATE_OK;
            $message = "Last tick {$lastTick->diffForHumans()}.";
        }

        return [
            'state'             => $state,
            'message'           => $message,
            'interval_seconds'  => $interval,
            'last_tick'         => $lastTick,
            'last_error'        => $lastError,
            'last_error_text'   => Settings::get('poller_last_error'),
            'last_dispatched'   => $dispatched,
        ];
    }

    public static function queue(): array
    {
        $pending  = self::count('jobs');
        $reserved = self::countWhere('jobs', fn ($q) => $q->whereNotNull('reserved_at'));
        $failed   = self::count('failed_jobs');

        $tickTs      = (int) Settings::get('queue_worker_last_tick', 0);
        $processedTs = (int) Settings::get('queue_worker_last_processed', 0);
        $failedTs    = (int) Settings::get('queue_worker_last_failed', 0);

        $lastTick      = $tickTs      > 0 ? Carbon::createFromTimestamp($tickTs)      : null;
        $lastProcessed = $processedTs > 0 ? Carbon::createFromTimestamp($processedTs) : null;
        $lastFailed    = $failedTs    > 0 ? Carbon::createFromTimestamp($failedTs)    : null;

        $lastActivity = AgentLog::query()
            ->whereIn('action', ['agent.took_task', 'agent.executing', 'agent.completed', 'agent.failed', 'run.completed'])
            ->latest('created_at')
            ->value('created_at');
        $lastActivityCarbon = $lastActivity ? Carbon::parse($lastActivity) : null;

        // Worker emits a `Looping` event each idle iteration (default sleep=3s).
        // Anything newer than 60s means a worker is alive.
        $heartbeatStaleAfter = 60;

        $enabled = Settings::bool('worker_enabled', true);

        if (! $enabled) {
            $state = self::STATE_DISABLED;
            $message = 'Queue worker is disabled (worker_enabled=false).';
        } elseif ($lastTick === null) {
            $state = self::STATE_DOWN;
            $message = 'No queue worker has ever checked in. Start it with `php artisan queue:work`.';
        } elseif ($lastTick->diffInSeconds(now()) > $heartbeatStaleAfter) {
            $state = self::STATE_DOWN;
            $message = "Worker last checked in {$lastTick->diffForHumans()} — looks down.";
        } elseif ($reserved > 0) {
            $state = self::STATE_OK;
            $message = "{$reserved} job(s) in flight.";
        } elseif ($pending > 0) {
            $state = self::STATE_STALE;
            $message = "Worker is alive but {$pending} job(s) are pending.";
        } else {
            $state = self::STATE_OK;
            $message = "Worker is alive and idle.";
        }

        return [
            'state'          => $state,
            'message'        => $message,
            'pending'        => $pending,
            'reserved'       => $reserved,
            'failed'         => $failed,
            'last_tick'      => $lastTick,
            'last_processed' => $lastProcessed,
            'last_failed'    => $lastFailed,
            'last_activity'  => $lastActivityCarbon,
        ];
    }

    private static function count(string $table): int
    {
        try {
            if (! Schema::hasTable($table)) return 0;
            return (int) DB::table($table)->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private static function countWhere(string $table, \Closure $cb): int
    {
        try {
            if (! Schema::hasTable($table)) return 0;
            $q = DB::table($table);
            $cb($q);
            return (int) $q->count();
        } catch (Throwable) {
            return 0;
        }
    }
}

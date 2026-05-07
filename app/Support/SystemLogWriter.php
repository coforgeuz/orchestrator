<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\SystemLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes lifecycle/output rows for the long-running processes (task
 * poller, queue worker) into system_logs so the admin UI can render
 * them. Mirrors AiTeamLog's shape but lives in a separate table — the
 * /admin/logs feed is for runs/agents, /admin/system-logs is for these.
 */
final class SystemLogWriter
{
    public static function poller(string $level, string $message, array $context = [], ?string $action = null): void
    {
        self::write(SystemLog::SERVICE_POLLER, $level, $message, $context, $action);
    }

    public static function queue(string $level, string $message, array $context = [], ?string $action = null): void
    {
        self::write(SystemLog::SERVICE_QUEUE, $level, $message, $context, $action);
    }

    public static function write(string $service, string $level, string $message, array $context = [], ?string $action = null): void
    {
        if (! Settings::bool('logging_enabled', true)) return;

        try {
            SystemLog::create([
                'service' => $service,
                'level'   => $level,
                'action'  => $action,
                'message' => $message,
                'context' => $context !== [] ? $context : null,
            ]);
        } catch (Throwable $e) {
            Log::log($level, "[{$service}] {$message}", $context + ['_log_persist_error' => $e->getMessage()]);
        }
    }
}

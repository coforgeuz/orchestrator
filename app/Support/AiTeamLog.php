<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around Log for the orchestration flow. Gated by
 * config('agents.logging_enabled') (env: AI_TEAM_LOG_ENABLED) so the
 * whole pipeline can be silenced without touching call sites.
 */
final class AiTeamLog
{
    public static function debug(string $message, array $context = []): void
    {
        if (! self::enabled()) {
            return;
        }
        Log::debug($message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        if (! self::enabled()) {
            return;
        }
        Log::info($message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        if (! self::enabled()) {
            return;
        }
        Log::warning($message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        if (! self::enabled()) {
            return;
        }
        Log::error($message, $context);
    }

    private static function enabled(): bool
    {
        return (bool) config('agents.logging_enabled', true);
    }
}

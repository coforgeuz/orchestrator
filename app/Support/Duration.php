<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Tiny helper for "how long did this take" strings. Used in run views
 * and outbound notifications so the wall-clock duration is rendered the
 * same way everywhere.
 */
final class Duration
{
    public static function humanize(?Carbon $from, ?Carbon $to = null): string
    {
        if ($from === null) {
            return '—';
        }
        $to = $to ?? Carbon::now();

        $seconds = max(0, (int) round($to->getTimestamp() - $from->getTimestamp()));
        if ($seconds < 60) {
            return $seconds.'s';
        }

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return $hours.'h '.$minutes.'m '.$secs.'s';
        }

        return $minutes.'m '.$secs.'s';
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\RequestException;
use Throwable;

final class HttpErrorContext
{
    /**
     * Extract HTTP status + truncated response body from a thrown Laravel
     * HTTP client error so log context can show *why* a tracker call (Jira
     * comment, assign, transition) failed instead of just the class name.
     *
     * Returns an empty array when the exception isn't an HTTP client error
     * so callers can merge it unconditionally.
     *
     * @return array{http_status?: int, response?: string}
     */
    public static function from(Throwable $e, int $maxBody = 1000): array
    {
        if (! $e instanceof RequestException) {
            return [];
        }

        $out = [];
        $status = $e->response?->status();
        if ($status !== null) {
            $out['http_status'] = $status;
        }
        $body = (string) $e->response?->body();
        if ($body !== '') {
            $out['response'] = mb_substr($body, 0, $maxBody);
        }

        return $out;
    }
}

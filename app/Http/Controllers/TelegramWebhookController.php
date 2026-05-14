<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Settings;
use App\Telegram\TelegramJoinHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Inbound Telegram webhook ingress. Verifies the {secret} path segment
 * and the X-Telegram-Bot-Api-Secret-Token header against the stored
 * webhook secret, then defers to TelegramJoinHandler (same code path
 * the polling command uses).
 *
 * CSRF is exempted in bootstrap/app.php for `telegram/webhook/*`.
 */
final class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, string $secret, TelegramJoinHandler $handler): Response
    {
        $expected = trim(Settings::string('telegram_webhook_secret', ''));

        if ($expected === '' || ! hash_equals($expected, $secret)) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        $header = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if (! hash_equals($expected, $header)) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        // Master switch off: acknowledge so Telegram doesn't retry forever,
        // but do nothing.
        if (! Settings::bool('telegram_enabled', false)) {
            return response('', Response::HTTP_OK);
        }

        $handler->handle((array) $request->json()->all());

        return response('', Response::HTTP_OK);
    }
}

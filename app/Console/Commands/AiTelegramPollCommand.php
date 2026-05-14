<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\AiTeamLog;
use App\Support\Settings;
use App\Telegram\TelegramClient;
use App\Telegram\TelegramJoinHandler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('ai:telegram:poll
    {--timeout=30 : Long-poll timeout (seconds) per getUpdates call.}
    {--once : Drain pending updates once, then exit.}')]
#[Description('Dev-mode Telegram update receiver. Uses getUpdates instead of a webhook.')]
final class AiTelegramPollCommand extends Command
{
    public function handle(TelegramClient $client, TelegramJoinHandler $handler): int
    {
        if (trim((string) config('services.telegram.bot_token', '')) === '') {
            $this->components->error('TELEGRAM_BOT_TOKEN is not set in .env.');

            return self::FAILURE;
        }

        // getUpdates and an active webhook are mutually exclusive; clear
        // any registered webhook so Telegram releases pending updates to
        // this poller.
        try {
            $client->deleteWebhook();
            $this->components->info('Cleared registered webhook so getUpdates can receive.');
        } catch (Throwable $e) {
            $this->components->warn("deleteWebhook failed: {$e->getMessage()}");
        }

        $timeout = max(0, (int) $this->option('timeout'));
        $once = (bool) $this->option('once');
        $offset = Settings::int('telegram_last_update_id', 0) + 1;

        $this->components->info("Polling Telegram (timeout={$timeout}s). Ctrl+C to stop.");

        do {
            try {
                $updates = $client->getUpdates($offset, $timeout);
            } catch (Throwable $e) {
                $this->components->error("getUpdates failed: {$e->getMessage()}");
                AiTeamLog::warning('[ai-team] telegram poll failed', [
                    'action' => 'telegram.poll.error',
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
                if ($once) {
                    return self::FAILURE;
                }
                sleep(5);

                continue;
            }

            foreach ($updates as $update) {
                $updateId = is_numeric($update['update_id'] ?? null) ? (int) $update['update_id'] : null;
                if ($updateId !== null) {
                    $offset = $updateId + 1;
                    Settings::set('telegram_last_update_id', $updateId);
                }

                if (! Settings::bool('telegram_enabled', false)) {
                    continue;
                }

                try {
                    $handler->handle($update);
                } catch (Throwable $e) {
                    $this->components->warn("update handler failed: {$e->getMessage()}");
                    AiTeamLog::warning('[ai-team] telegram update handler failed', [
                        'action' => 'telegram.poll.handler_failed',
                        'update_id' => $updateId,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        } while (! $once);

        return self::SUCCESS;
    }
}

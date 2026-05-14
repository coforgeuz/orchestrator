<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Settings;
use App\Telegram\TelegramClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('ai:telegram:disable
    {--clear-webhook : Also call deleteWebhook on the Telegram side.}')]
#[Description('Turn off Telegram notifications; optionally clear the registered webhook.')]
final class AiTelegramDisableCommand extends Command
{
    public function handle(TelegramClient $client): int
    {
        Settings::set('telegram_enabled', false);
        $this->components->info('Telegram notifications disabled.');

        if ($this->option('clear-webhook')) {
            try {
                $client->deleteWebhook();
                $this->components->info('Webhook cleared on Telegram.');
            } catch (Throwable $e) {
                $this->components->warn('deleteWebhook failed: '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}

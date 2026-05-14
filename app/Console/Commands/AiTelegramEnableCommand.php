<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Settings;
use App\Telegram\TelegramClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

#[Signature('ai:telegram:enable
    {--webhook-url= : If set, registers this URL with Telegram via setWebhook (must already include the /telegram/webhook/<secret> path).}')]
#[Description('Turn on Telegram notifications. Prompts for the bot token when empty and validates it via getMe.')]
final class AiTelegramEnableCommand extends Command
{
    public function handle(TelegramClient $client): int
    {
        $token = trim(Settings::string('telegram_bot_token', ''));
        if ($token === '') {
            $token = trim((string) $this->secret('Telegram bot token (from BotFather)'));
            if ($token === '') {
                $this->components->error('No bot token provided. Aborting.');

                return self::FAILURE;
            }
            Settings::set('telegram_bot_token', $token);
        }

        if (trim(Settings::string('telegram_webhook_secret', '')) === '') {
            Settings::set('telegram_webhook_secret', Str::random(40));
            $this->components->info('Generated a new telegram_webhook_secret.');
        }

        // Flip the master switch BEFORE getMe so the client can read the token
        // from settings without other gates blocking it.
        Settings::set('telegram_enabled', true);

        try {
            $me = $client->getMe();
        } catch (Throwable $e) {
            $this->components->error('getMe failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $username = is_string($me['username'] ?? null) ? (string) $me['username'] : '';
        if ($username !== '') {
            Settings::set('telegram_bot_username', $username);
        }

        $this->components->info("Telegram notifications enabled. Bot: @{$username}");

        $webhookUrl = (string) $this->option('webhook-url');
        if ($webhookUrl !== '') {
            try {
                $client->setWebhook($webhookUrl, Settings::string('telegram_webhook_secret', ''));
                $this->components->info("Webhook registered at {$webhookUrl}.");
            } catch (Throwable $e) {
                $this->components->warn('setWebhook failed: '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}

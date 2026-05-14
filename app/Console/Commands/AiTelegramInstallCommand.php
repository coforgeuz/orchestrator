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

#[Signature('ai:telegram:install
    {--url= : Public webhook URL. Defaults to APP_URL + /telegram/webhook/<secret>.}
    {--reset-secret : Discard the stored webhook secret and generate a new one before registering.}')]
#[Description('One-shot: register the Telegram webhook URL and publish the /join command menu.')]
final class AiTelegramInstallCommand extends Command
{
    public function handle(TelegramClient $client): int
    {
        if (trim((string) config('services.telegram.bot_token', '')) === '') {
            $this->components->error('TELEGRAM_BOT_TOKEN is not set in .env.');

            return self::FAILURE;
        }

        if ($this->option('reset-secret') || trim(Settings::string('telegram_webhook_secret', '')) === '') {
            Settings::set('telegram_webhook_secret', Str::random(40));
        }
        $secret = Settings::string('telegram_webhook_secret', '');

        $url = (string) ($this->option('url') ?: url('/telegram/webhook/'.$secret));

        try {
            $client->setWebhook($url, $secret);
            $this->components->info("Webhook registered: {$url}");
        } catch (Throwable $e) {
            $this->components->error("setWebhook failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        try {
            $client->setMyCommands([
                ['command' => 'join', 'description' => 'Join ai-team notifications using a join token.'],
            ]);
            $this->components->info('/join command published in the bot menu.');
        } catch (Throwable $e) {
            $this->components->warn("setMyCommands failed: {$e->getMessage()}");
        }

        return self::SUCCESS;
    }
}

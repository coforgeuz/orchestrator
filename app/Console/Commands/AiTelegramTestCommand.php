<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TelegramRecipient;
use App\Telegram\TelegramClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('ai:telegram:test
    {--message= : Override the default smoke-test message.}')]
#[Description('Send a smoke-test message to every enabled Telegram recipient.')]
final class AiTelegramTestCommand extends Command
{
    public function handle(TelegramClient $client): int
    {
        $text = (string) ($this->option('message') ?: 'ai-team Telegram test message. If you see this, notifications are wired up.');

        $recipients = TelegramRecipient::where('enabled', true)->get();
        if ($recipients->isEmpty()) {
            $this->components->warn('No enabled recipients. Issue an ai:telegram:token deep link first.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;
        foreach ($recipients as $r) {
            try {
                $client->sendMessage((int) $r->chat_id, $text);
                $sent++;
            } catch (Throwable $e) {
                $failed++;
                $this->components->warn("send to chat {$r->chat_id} failed: ".$e->getMessage());
            }
        }

        $this->components->info("Sent={$sent} failed={$failed}.");

        return self::SUCCESS;
    }
}

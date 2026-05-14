<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TelegramRecipient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:telegram:recipients')]
#[Description('List registered Telegram recipients.')]
final class AiTelegramRecipientsCommand extends Command
{
    public function handle(): int
    {
        $rows = TelegramRecipient::query()
            ->orderBy('id')
            ->get()
            ->map(static fn (TelegramRecipient $r): array => [
                'chat_id' => $r->chat_id,
                'display_name' => $r->display_name ?: ($r->username ? '@'.$r->username : ''),
                'enabled' => $r->enabled ? 'yes' : 'no',
                'authorized_at' => $r->authorized_at?->toDateTimeString() ?? '',
            ])
            ->all();

        if ($rows === []) {
            $this->components->info('No Telegram recipients registered yet.');

            return self::SUCCESS;
        }

        $this->table(['chat_id', 'display_name', 'enabled', 'authorized_at'], $rows);

        return self::SUCCESS;
    }
}

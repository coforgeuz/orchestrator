<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TelegramAuthToken;
use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('ai:telegram:token
    {--label= : Free-form label, e.g. recipient name.}
    {--ttl=86400 : Seconds the token stays valid (default 1 day).}')]
#[Description('Mint a one-shot Telegram /start token and print the deep link.')]
final class AiTelegramTokenCommand extends Command
{
    public function handle(): int
    {
        $ttl = max(0, (int) $this->option('ttl'));
        $expiresAt = $ttl > 0 ? now()->addSeconds($ttl) : null;

        $token = Str::random(32);

        TelegramAuthToken::create([
            'token' => $token,
            'label' => $this->option('label') ?: null,
            'expires_at' => $expiresAt,
        ]);

        $botUsername = trim(Settings::string('telegram_bot_username', ''));
        if ($botUsername === '') {
            $this->components->warn('telegram_bot_username is empty. Run ai:telegram:enable first; the deep link below will be incomplete.');
        }

        $link = 'https://t.me/'.$botUsername.'?start='.$token;

        $this->components->info('Token issued.');
        $this->line('  Token:    '.$token);
        $this->line('  Expires:  '.($expiresAt?->toIso8601String() ?? 'never'));
        $this->line('  Deeplink: '.$link);

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:setting {key} {value?}')]
#[Description('Get or set an ai-team setting (omit value to read).')]
final class AiSettingCommand extends Command
{
    public function handle(): int
    {
        $key = (string) $this->argument('key');
        $value = $this->argument('value');

        if ($value === null) {
            $current = Settings::get($key);
            $this->line(is_string($current) ? $current : ($current ?? '(unset)'));
            return self::SUCCESS;
        }

        Settings::set($key, (string) $value);
        $this->components->info("Set '{$key}' = '{$value}'.");
        return self::SUCCESS;
    }
}

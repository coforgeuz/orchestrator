<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AiDriver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:driver:add
    {name : Unique driver name (e.g. claude-cli, claude-api).}
    {--transport=cli : api or cli.}
    {--provider= : Prism provider (api transport).}
    {--model= : Model name (api transport).}
    {--api-key= : API key (api transport).}
    {--binary= : Binary (cli transport).}
    {--args=* : CLI args (repeatable).}
    {--timeout=600}
    {--default : Mark this driver as the default.}
    {--disabled : Create disabled.}')]
#[Description('Add an AI driver row.')]
final class AiDriverAddCommand extends Command
{
    public function handle(): int
    {
        if ($this->option('default')) {
            AiDriver::query()->update(['is_default' => false]);
        }

        $row = AiDriver::updateOrCreate(['name' => (string) $this->argument('name')], [
            'transport' => (string) $this->option('transport'),
            'provider' => $this->option('provider') ?: null,
            'model' => $this->option('model') ?: null,
            'api_key' => $this->option('api-key') ?: null,
            'binary' => $this->option('binary') ?: null,
            'args' => $this->option('args') ?: null,
            'timeout' => (int) $this->option('timeout'),
            'is_default' => (bool) $this->option('default'),
            'enabled' => ! $this->option('disabled'),
        ]);

        $this->components->info("Saved driver '{$row->name}'.");
        return self::SUCCESS;
    }
}

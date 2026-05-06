<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TrackerConfig;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:tracker:add
    {name : Unique tracker config name.}
    {--type=jira}
    {--base-url=}
    {--email=}
    {--token=}
    {--account-id=}
    {--disabled}')]
#[Description('Add a tracker workspace credentials row.')]
final class AiTrackerAddCommand extends Command
{
    public function handle(): int
    {
        $row = TrackerConfig::updateOrCreate(['name' => (string) $this->argument('name')], [
            'type' => (string) $this->option('type'),
            'base_url' => rtrim((string) $this->option('base-url'), '/'),
            'email' => (string) $this->option('email'),
            'api_token' => (string) $this->option('token'),
            'account_id' => (string) $this->option('account-id'),
            'enabled' => ! $this->option('disabled'),
        ]);

        $this->components->info("Saved tracker config '{$row->name}'.");
        return self::SUCCESS;
    }
}

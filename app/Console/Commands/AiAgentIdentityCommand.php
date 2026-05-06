<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\AgentTrackerIdentity;
use App\Models\TrackerConfig;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:agent:identity
    {agent : Agent name.}
    {tracker : Tracker config name.}
    {--email=}
    {--token=}
    {--account-id=}')]
#[Description('Set per-tracker identity (email/token/accountId) for an agent.')]
final class AiAgentIdentityCommand extends Command
{
    public function handle(): int
    {
        $agent = Agent::where('name', (string) $this->argument('agent'))->firstOrFail();
        $tracker = TrackerConfig::where('name', (string) $this->argument('tracker'))->firstOrFail();

        AgentTrackerIdentity::updateOrCreate(
            ['agent_id' => $agent->id, 'tracker_config_id' => $tracker->id],
            [
                'email' => (string) $this->option('email'),
                'api_token' => (string) $this->option('token'),
                'account_id' => (string) $this->option('account-id'),
            ],
        );

        $this->components->info("Saved identity for '{$agent->name}' on '{$tracker->name}'.");
        return self::SUCCESS;
    }
}

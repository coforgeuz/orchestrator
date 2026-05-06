<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:agent:assign
    {agent : Agent name.}
    {project : Project name.}
    {--detach : Remove instead of attaching.}')]
#[Description('Assign an agent to a project (or detach with --detach).')]
final class AiAgentAssignCommand extends Command
{
    public function handle(): int
    {
        $agent = Agent::where('name', (string) $this->argument('agent'))->firstOrFail();
        $project = Project::where('name', (string) $this->argument('project'))->firstOrFail();

        if ($this->option('detach')) {
            $project->agents()->detach($agent->id);
            $this->components->info("Detached agent '{$agent->name}' from project '{$project->name}'.");
        } else {
            $project->agents()->syncWithoutDetaching([$agent->id]);
            $this->components->info("Assigned agent '{$agent->name}' to project '{$project->name}'.");
        }

        return self::SUCCESS;
    }
}

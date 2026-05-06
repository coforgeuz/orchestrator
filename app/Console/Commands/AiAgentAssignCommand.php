<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('ai:agent:assign
    {agent : Agent name.}
    {project : Project name.}
    {--path= : Project-path label or absolute path. Omit to attach to all paths.}
    {--detach : Remove instead of attaching.}')]
#[Description('Attach an agent to one or more paths within a project (or detach with --detach).')]
final class AiAgentAssignCommand extends Command
{
    public function handle(): int
    {
        $agent = Agent::where('name', (string) $this->argument('agent'))->firstOrFail();
        $project = Project::where('name', (string) $this->argument('project'))->firstOrFail();

        $pathQuery = $project->paths();
        if ($pathSel = (string) $this->option('path')) {
            $pathQuery = $pathQuery->where(function ($q) use ($pathSel): void {
                $q->where('label', $pathSel)->orWhere('path', $pathSel);
            });
        }
        $paths = $pathQuery->get();

        if ($paths->isEmpty()) {
            $this->components->error("No matching paths on project '{$project->name}'.");
            return self::FAILURE;
        }

        if ($this->option('detach')) {
            DB::table('agent_project_path')
                ->where('agent_id', $agent->id)
                ->whereIn('project_path_id', $paths->pluck('id'))
                ->delete();
            $this->components->info("Detached '{$agent->name}' from {$paths->count()} path(s) on '{$project->name}'.");
            return self::SUCCESS;
        }

        $now = now();
        foreach ($paths as $p) {
            DB::table('agent_project_path')->updateOrInsert(
                ['agent_id' => $agent->id, 'project_path_id' => $p->id],
                ['project_id' => $project->id, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $this->components->info("Attached '{$agent->name}' to {$paths->count()} path(s) on '{$project->name}'.");
        return self::SUCCESS;
    }
}

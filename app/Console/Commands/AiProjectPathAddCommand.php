<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\ProjectPath;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:project:path:add
    {project : Project name.}
    {path : Filesystem path.}
    {--label=}
    {--default : Mark as the project\'s default path.}')]
#[Description('Attach a working-directory path to a project.')]
final class AiProjectPathAddCommand extends Command
{
    public function handle(): int
    {
        $project = Project::where('name', (string) $this->argument('project'))->firstOrFail();

        if ($this->option('default')) {
            $project->paths()->update(['is_default' => false]);
        }

        ProjectPath::updateOrCreate(
            ['project_id' => $project->id, 'path' => (string) $this->argument('path')],
            ['label' => $this->option('label') ?: null, 'is_default' => (bool) $this->option('default')],
        );

        $this->components->info("Path attached to project '{$project->name}'.");
        return self::SUCCESS;
    }
}

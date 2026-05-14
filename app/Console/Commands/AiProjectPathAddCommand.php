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
    {--base-branch= : Base branch for `gh pr create --base <branch>` from this path. Omit to use the repo default.}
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
            [
                'label' => $this->option('label') ?: null,
                'base_branch' => $this->option('base-branch') ?: null,
                'is_default' => (bool) $this->option('default'),
            ],
        );

        $this->components->info("Path attached to project '{$project->name}'.");

        return self::SUCCESS;
    }
}

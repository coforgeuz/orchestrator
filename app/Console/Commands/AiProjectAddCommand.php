<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\TrackerConfig;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:project:add
    {name : Unique project name.}
    {--tracker= : Tracker config name (required).}
    {--key= : Tracker project key (e.g. KAN).}
    {--path=* : Working directories (repeatable; first is default unless --default-path is set).}
    {--default-path= : Path to mark as default.}
    {--base-branch= : Default PR base branch applied to every path created here. Per-path overrides use ai:project:path:add.}
    {--disabled}')]
#[Description('Create a project bound to a tracker config, with one or more paths.')]
final class AiProjectAddCommand extends Command
{
    public function handle(): int
    {
        $trackerName = (string) $this->option('tracker');
        $tracker = TrackerConfig::where('name', $trackerName)->firstOrFail();

        $project = Project::updateOrCreate(['name' => (string) $this->argument('name')], [
            'tracker_config_id' => $tracker->id,
            'tracker_project_key' => strtoupper((string) $this->option('key')),
            'enabled' => ! $this->option('disabled'),
        ]);

        $paths = (array) $this->option('path');
        $defaultPath = (string) $this->option('default-path') ?: ($paths[0] ?? '');
        $baseBranch = $this->option('base-branch') ?: null;

        foreach ($paths as $path) {
            ProjectPath::updateOrCreate(
                ['project_id' => $project->id, 'path' => $path],
                [
                    'is_default' => $path === $defaultPath,
                    'base_branch' => $baseBranch,
                ],
            );
        }

        $this->components->info("Saved project '{$project->name}' with ".count($paths).' path(s).');

        return self::SUCCESS;
    }
}

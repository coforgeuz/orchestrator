<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\TrackerConfig;
use App\Support\ProjectResolver;

function makeProjectFor(?string $path = null): Project
{
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    if ($path !== null) {
        ProjectPath::create(['project_id' => $project->id, 'path' => $path, 'is_default' => true]);
    }
    return $project;
}

it('returns the default path for the project', function (): void {
    $project = makeProjectFor(sys_get_temp_dir());
    expect((new ProjectResolver())->resolve($project))->toBe(sys_get_temp_dir());
});

it('returns the first path when none flagged default', function (): void {
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    ProjectPath::create(['project_id' => $project->id, 'path' => sys_get_temp_dir(), 'is_default' => false]);

    expect((new ProjectResolver())->resolve($project))->toBe(sys_get_temp_dir());
});

it('throws when no paths are configured', function (): void {
    $project = makeProjectFor();
    (new ProjectResolver())->resolve($project);
})->throws(RuntimeException::class, 'no paths configured');

it('throws when path does not exist on disk', function (): void {
    $project = makeProjectFor('/nope/does/not/exist/12345');
    (new ProjectResolver())->resolve($project);
})->throws(RuntimeException::class, 'does not exist');

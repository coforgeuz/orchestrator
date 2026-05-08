<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\Run;
use App\Models\TaskRun;
use App\Models\TrackerConfig;
use App\Models\User;

function makeAdminForRunShow(): User
{
    return User::create([
        'name' => 'Admin',
        'email' => 'admin-runshow-'.uniqid().'@example.test',
        'password' => 'secret',
    ]);
}

it('groups the run-show working dirs by role from each TaskRun.working_dir', function (): void {
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);
    $project = Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'KAN',
    ]);

    $repoRoot = '/tmp/repo-'.uniqid();
    ProjectPath::create([
        'project_id' => $project->id,
        'path' => $repoRoot,
        'label' => 'main repo',
        'is_default' => true,
    ]);

    $worktree = $repoRoot.'/.team/worktrees/kan-1';

    $run = Run::create([
        'issue_key' => 'KAN-1',
        'project_id' => $project->id,
        'working_dir' => $repoRoot,
        'status' => Run::STATUS_RUNNING,
    ]);

    TaskRun::create([
        'run_id' => $run->id,
        'task_id' => 'pm-1',
        'role' => 'pm',
        'title' => 'Plan',
        'description' => '',
        'depends_on' => [],
        'working_dir' => $worktree,
    ]);
    TaskRun::create([
        'run_id' => $run->id,
        'task_id' => 'be-1',
        'role' => 'backend',
        'title' => 'Implement',
        'description' => '',
        'depends_on' => [],
        'working_dir' => $worktree,
    ]);

    $resp = $this->actingAs(makeAdminForRunShow())
        ->get(route('admin.runs.show', $run))
        ->assertOk();

    $grouped = $resp->viewData('workingDirs');

    expect($grouped)->toHaveKey('pm');
    expect($grouped)->toHaveKey('backend');
    expect($grouped)->not->toHaveKey('run'); // no fallback when TaskRuns have cwds
    expect($grouped['pm'])->toBe([['path' => $worktree, 'label' => 'main repo']]);
    expect($grouped['backend'])->toBe([['path' => $worktree, 'label' => 'main repo']]);
});

it('falls back to Run.working_dir under a generic bucket when no TaskRun has a cwd', function (): void {
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);
    $project = Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'KAN',
    ]);

    $repoRoot = '/tmp/repo-'.uniqid();
    ProjectPath::create([
        'project_id' => $project->id,
        'path' => $repoRoot,
        'label' => 'main repo',
        'is_default' => true,
    ]);

    $run = Run::create([
        'issue_key' => 'KAN-2',
        'project_id' => $project->id,
        'working_dir' => $repoRoot,
        'status' => Run::STATUS_RUNNING,
    ]);

    TaskRun::create([
        'run_id' => $run->id,
        'task_id' => 'pm-1',
        'role' => 'pm',
        'title' => 'Plan',
        'description' => '',
        'depends_on' => [],
    ]);

    $resp = $this->actingAs(makeAdminForRunShow())
        ->get(route('admin.runs.show', $run))
        ->assertOk();

    $grouped = $resp->viewData('workingDirs');

    expect($grouped)->toBe([
        'run' => [['path' => $repoRoot, 'label' => 'main repo']],
    ]);
});

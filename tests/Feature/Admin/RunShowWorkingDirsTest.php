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

it('renders a PR link per repo from pr_urls, labelled by project_path', function (): void {
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);
    $project = Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'KAN',
    ]);

    $beRoot = '/tmp/be-'.uniqid();
    $feRoot = '/tmp/fe-'.uniqid();
    ProjectPath::create([
        'project_id' => $project->id,
        'path' => $beRoot,
        'label' => 'backend',
        'is_default' => true,
    ]);
    ProjectPath::create([
        'project_id' => $project->id,
        'path' => $feRoot,
        'label' => 'frontend',
    ]);

    $beWorktree = $beRoot.'/.team/worktrees/kan-1';
    $feWorktree = $feRoot.'/.team/worktrees/kan-1';

    $run = Run::create([
        'issue_key' => 'KAN-1',
        'project_id' => $project->id,
        'working_dir' => $beRoot,
        'status' => Run::STATUS_COMPLETED,
        'pr_url' => 'https://github.com/x/be/pull/1',
        'pr_urls' => [
            $beWorktree => 'https://github.com/x/be/pull/1',
            $feWorktree => 'https://github.com/x/fe/pull/1',
        ],
    ]);

    $resp = $this->actingAs(makeAdminForRunShow())
        ->get(route('admin.runs.show', $run))
        ->assertOk()
        ->assertSee('https://github.com/x/be/pull/1', false)
        ->assertSee('https://github.com/x/fe/pull/1', false);

    $links = $resp->viewData('prLinks');

    expect($links)->toBe([
        ['url' => 'https://github.com/x/be/pull/1', 'label' => 'backend'],
        ['url' => 'https://github.com/x/fe/pull/1', 'label' => 'frontend'],
    ]);
});

it('falls back to legacy pr_url when pr_urls is empty', function (): void {
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);
    $project = Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'KAN',
    ]);

    $run = Run::create([
        'issue_key' => 'KAN-3',
        'project_id' => $project->id,
        'working_dir' => '/tmp/legacy',
        'status' => Run::STATUS_COMPLETED,
        'pr_url' => 'https://github.com/x/legacy/pull/9',
    ]);

    $resp = $this->actingAs(makeAdminForRunShow())
        ->get(route('admin.runs.show', $run))
        ->assertOk();

    expect($resp->viewData('prLinks'))->toBe([
        ['url' => 'https://github.com/x/legacy/pull/9', 'label' => 'PR'],
    ]);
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

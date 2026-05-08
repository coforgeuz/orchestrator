<?php

declare(strict_types=1);

use App\GitHub\ProcessCommandRunner;
use App\GitHub\WorktreeManager;
use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\TrackerConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Spin up an isolated git repo on disk so we can drive WorktreeManager
 * end-to-end against real `git worktree` plumbing. Cleanup happens via
 * the registered shutdown function plus the local pest afterEach.
 */
function makeTempGitRepo(): string
{
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ai-team-wt-'.bin2hex(random_bytes(4));
    mkdir($base, 0o755, true);

    foreach ([
        ['git', 'init', '-q', '-b', 'main'],
        ['git', 'config', 'user.email', 'test@example.com'],
        ['git', 'config', 'user.name', 'Test'],
        ['git', 'config', 'commit.gpgsign', 'false'],
    ] as $cmd) {
        (new Process($cmd, $base))->mustRun();
    }
    file_put_contents($base.DIRECTORY_SEPARATOR.'README.md', "init\n");
    (new Process(['git', 'add', '-A'], $base))->mustRun();
    (new Process(['git', 'commit', '-q', '-m', 'init'], $base))->mustRun();

    register_shutdown_function(static function () use ($base): void {
        if (is_dir($base)) {
            (new Process(['rm', '-rf', $base]))->run();
        }
        $sibling = $base.'-worktrees';
        if (is_dir($sibling)) {
            (new Process(['rm', '-rf', $sibling]))->run();
        }
    });

    return $base;
}

function makeProjectPathFor(string $repo): ProjectPath
{
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);
    $project = Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'TODO',
    ]);

    return ProjectPath::create([
        'project_id' => $project->id,
        'path' => $repo,
        'is_default' => true,
    ]);
}

it('creates a worktree at the deterministic sibling path with a fresh branch', function (): void {
    $repo = makeTempGitRepo();
    $manager = new WorktreeManager(new ProcessCommandRunner);
    $projectPath = makeProjectPathFor($repo);

    $path = $manager->create($projectPath, 'todo-1-do-thing');

    expect($path)->toBe($repo.'-worktrees'.DIRECTORY_SEPARATOR.'todo-1-do-thing');
    expect(is_dir($path))->toBeTrue();
    expect(is_file($path.DIRECTORY_SEPARATOR.'README.md'))->toBeTrue();
});

it('reuses an existing worktree directory without erroring', function (): void {
    $repo = makeTempGitRepo();
    $manager = new WorktreeManager(new ProcessCommandRunner);
    $projectPath = makeProjectPathFor($repo);

    $first = $manager->create($projectPath, 'todo-1-reuse');
    $second = $manager->create($projectPath, 'todo-1-reuse');

    expect($second)->toBe($first);
    expect(is_dir($first))->toBeTrue();
});

it('removes a worktree previously created', function (): void {
    $repo = makeTempGitRepo();
    $manager = new WorktreeManager(new ProcessCommandRunner);
    $projectPath = makeProjectPathFor($repo);

    $path = $manager->create($projectPath, 'todo-1-rm');
    expect(is_dir($path))->toBeTrue();

    $manager->remove($path);
    expect(is_dir($path))->toBeFalse();
});

it('flattens slashes in branch names so each worktree is one directory', function (): void {
    $repo = makeTempGitRepo();
    $manager = new WorktreeManager(new ProcessCommandRunner);
    $projectPath = makeProjectPathFor($repo);

    $path = $manager->create($projectPath, 'feat/foo-bar');

    // Branch keeps its slash inside git, but the on-disk directory is flat.
    expect($path)->toBe($repo.'-worktrees'.DIRECTORY_SEPARATOR.'feat-foo-bar');
    expect(is_dir($path))->toBeTrue();
});

it('throws when the project path does not exist on disk', function (): void {
    $missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ai-team-missing-'.bin2hex(random_bytes(4));
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);
    $project = Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'TODO',
    ]);
    $projectPath = ProjectPath::create([
        'project_id' => $project->id,
        'path' => $missing,
        'is_default' => true,
    ]);

    $manager = new WorktreeManager(new ProcessCommandRunner);

    expect(fn () => $manager->create($projectPath, 'br'))
        ->toThrow(RuntimeException::class);
});

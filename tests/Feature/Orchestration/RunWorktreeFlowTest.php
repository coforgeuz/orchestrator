<?php

declare(strict_types=1);

use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Agents\Roles\ProjectManagerAgent;
use App\AI\Contracts\LlmDriver;
use App\AI\Contracts\ProviderRegistry;
use App\GitHub\BranchNamer;
use App\GitHub\GitHubService;
use App\GitHub\MergedWorktreeCleaner;
use App\GitHub\ProcessCommandRunner;
use App\GitHub\WorktreeManager;
use App\Models\Agent as AgentModel;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\Run;
use App\Models\TaskRun;
use App\Models\TrackerConfig;
use App\Orchestration\DependencyChecker;
use App\Orchestration\Jobs\FinalizeRun;
use App\Orchestration\Orchestrator;
use App\Orchestration\PromptComposer;
use App\Support\ProjectResolver;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\FakeLlmDriver;

function bootTempRepo(): string
{
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ai-team-flow-'.bin2hex(random_bytes(4));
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
        (new Process(['rm', '-rf', $base]))->run();
    });

    return $base;
}

function flowStubTrackerRegistry(): TrackerRegistry
{
    $tracker = new class implements TaskTracker
    {
        public function name(): string
        {
            return 'jira';
        }

        public function searchOpenTasks(): array
        {
            return [];
        }

        public function getTransitions(string $taskId): array
        {
            return [];
        }

        public function transition(string $taskId, string $targetStatusName): void {}

        public function addComment(string $taskId, string $body, ?Role $author = null): void {}

        public function assign(string $taskId, Role $assignee, ?Role $author = null): void {}

        public function unassign(string $taskId): void {}

        public function removeLabels(string $taskId, array $labels): void {}

        public function isResolved(string $taskId): bool
        {
            return false;
        }
    };

    return new class($tracker) implements TrackerRegistry
    {
        public function __construct(private TaskTracker $tracker) {}

        public function for(Project $project): TaskTracker
        {
            return $this->tracker;
        }

        public function types(): array
        {
            return ['jira'];
        }
    };
}

function flowMakeProject(string $repoPath): Project
{
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);
    $project = Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'TODO',
    ]);
    ProjectPath::create([
        'project_id' => $project->id,
        'path' => $repoPath,
        'is_default' => true,
    ]);
    $driver = AiDriver::create(['name' => 'd-'.uniqid(), 'transport' => 'cli', 'binary' => '/bin/echo', 'enabled' => true]);
    $pm = AgentModel::create([
        'name' => 'pm-'.uniqid(),
        'role' => Role::ProjectManager->value,
        'skill' => 'plan',
        'class_override' => ProjectManagerAgent::class,
        'driver_id' => $driver->id,
        'enabled' => true,
    ]);
    $project->agents()->attach($pm->id);

    return $project;
}

function flowOrchestrator(): Orchestrator
{
    $registry = new class implements ProviderRegistry
    {
        public function resolve(?string $driverName = null): LlmDriver
        {
            return new FakeLlmDriver(
                responses: [json_encode(['action' => 'plan', 'plan' => [
                    ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd'],
                ]])],
                name: 'fake',
            );
        }
    };

    $runner = new ProcessCommandRunner;
    $worktrees = new WorktreeManager($runner);

    return new Orchestrator(
        new AgentFactory($registry),
        new ProjectResolver,
        new PromptComposer,
        flowStubTrackerRegistry(),
        new DependencyChecker,
        $worktrees,
        new BranchNamer,
        new MergedWorktreeCleaner($runner, $worktrees),
    );
}

function flowTaskItem(string $id = 'TODO-1', string $title = 'Add filter'): TaskItem
{
    return new TaskItem(
        id: $id,
        projectId: 'TODO',
        title: $title,
        description: 'detail',
        type: 'Story',
        priority: 'Medium',
        assignee: 'Sue',
        status: 'To Do',
        changeFingerprint: 'fp',
        comments: [],
        tracker: 'jira',
    );
}

it('creates a worktree at the sibling path and stores its path on the Run', function (): void {
    Queue::fake();
    $repo = bootTempRepo();
    $project = flowMakeProject($repo);

    $run = flowOrchestrator()->startForTask(flowTaskItem(), returned: false, project: $project);

    $expectedRoot = $repo.DIRECTORY_SEPARATOR.'.team'.DIRECTORY_SEPARATOR.'worktrees';

    expect($run->working_dir)->toStartWith($expectedRoot.DIRECTORY_SEPARATOR);
    expect(is_dir($run->working_dir))->toBeTrue();
    expect(is_file($run->working_dir.DIRECTORY_SEPARATOR.'README.md'))->toBeTrue();
    // Branch matches BranchNamer output for this issue/title.
    $expected = (new BranchNamer)->name('TODO-1', 'Add filter');
    expect($run->working_dir)->toEndWith(DIRECTORY_SEPARATOR.$expected);
});

it('reuses the same worktree on a second run for the same issue (idempotent)', function (): void {
    Queue::fake();
    $repo = bootTempRepo();
    $project = flowMakeProject($repo);

    $run1 = flowOrchestrator()->startForTask(flowTaskItem(), returned: false, project: $project);
    $first = $run1->working_dir;

    // Simulate a second pickup of the same issue (different Run row, same branch).
    $run2 = flowOrchestrator()->startForTask(flowTaskItem(), returned: true, project: $project);
    expect($run2->working_dir)->toBe($first);
    expect(is_dir($first))->toBeTrue();
});

it('cleans up the worktree on successful FinalizeRun', function (): void {
    Queue::fake();
    $repo = bootTempRepo();
    $project = flowMakeProject($repo);

    $run = flowOrchestrator()->startForTask(flowTaskItem(), returned: false, project: $project);
    $worktree = $run->working_dir;

    expect(is_dir($worktree))->toBeTrue();

    // Mark the seeded TaskRun as completed so FinalizeRun considers the run successful.
    TaskRun::where('run_id', $run->id)->update(['status' => TaskRun::STATUS_COMPLETED]);

    // Drive the finaliser directly. PR opening is best-effort and will fail
    // (no remote); FinalizeRun catches that and continues to the cleanup step.
    $job = new FinalizeRun($run->id);
    $job->handle(
        flowStubTrackerRegistry(),
        new GitHubService(new ProcessCommandRunner, new BranchNamer),
        new WorktreeManager(new ProcessCommandRunner),
    );

    expect(is_dir($worktree))->toBeFalse();
    expect(Run::find($run->id)->status)->toBe(Run::STATUS_COMPLETED);
});

it('retains the worktree on FinalizeRun when any TaskRun has failed', function (): void {
    Queue::fake();
    $repo = bootTempRepo();
    $project = flowMakeProject($repo);

    $run = flowOrchestrator()->startForTask(flowTaskItem(), returned: false, project: $project);
    $worktree = $run->working_dir;

    // One failed task → worktree must stay on disk for debugging.
    TaskRun::where('run_id', $run->id)->update(['status' => TaskRun::STATUS_FAILED]);

    $job = new FinalizeRun($run->id);
    $job->handle(
        flowStubTrackerRegistry(),
        new GitHubService(new ProcessCommandRunner, new BranchNamer),
        new WorktreeManager(new ProcessCommandRunner),
    );

    expect(is_dir($worktree))->toBeTrue();
});

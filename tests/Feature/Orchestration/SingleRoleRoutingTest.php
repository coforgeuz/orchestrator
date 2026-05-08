<?php

declare(strict_types=1);

use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Agents\Roles\ProjectManagerAgent;
use App\AI\Contracts\LlmDriver;
use App\AI\Contracts\ProviderRegistry;
use App\GitHub\BranchNamer;
use App\GitHub\MergedWorktreeCleaner;
use App\GitHub\WorktreeManager;
use App\Models\Agent as AgentModel;
use App\Models\AgentTrackerIdentity;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\Run;
use App\Models\TaskRun;
use App\Models\TrackerConfig;
use App\Orchestration\DependencyChecker;
use App\Orchestration\Jobs\RunAgentTask;
use App\Orchestration\Orchestrator;
use App\Orchestration\PromptComposer;
use App\Support\ProjectResolver;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeCommandRunner;
use Tests\Support\FakeLlmDriver;

function stubTrackerForSingleRole(): TrackerRegistry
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

function makeOrchestratorForSingleRole(): Orchestrator
{
    $registry = new class implements ProviderRegistry
    {
        public function resolve(?string $driverName = null): LlmDriver
        {
            return new FakeLlmDriver(responses: ['x'], name: 'fake');
        }
    };

    $runner = new FakeCommandRunner;
    $worktrees = new WorktreeManager($runner);

    return new Orchestrator(
        new AgentFactory($registry),
        new ProjectResolver,
        new PromptComposer,
        stubTrackerForSingleRole(),
        new DependencyChecker,
        $worktrees,
        new BranchNamer,
        new MergedWorktreeCleaner($runner, $worktrees),
    );
}

function setupBackendOnlyProject(string $beAccountId): Project
{
    $tracker = TrackerConfig::create([
        'name' => 'jira-main', 'type' => 'jira',
        'base_url' => 'https://x.atlassian.net', 'email' => 'svc@x.com',
        'api_token' => 't', 'account_id' => 'svc-acc', 'enabled' => true,
    ]);
    $project = Project::create([
        'name' => 'p', 'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'TODO', 'enabled' => true,
    ]);
    ProjectPath::create([
        'project_id' => $project->id, 'path' => sys_get_temp_dir(), 'is_default' => true,
    ]);
    $driver = AiDriver::create(['name' => 'd', 'transport' => 'cli', 'binary' => '/bin/echo', 'enabled' => true]);
    $be = AgentModel::create([
        'name' => 'be', 'role' => Role::Backend->value, 'skill' => 'system prompt',
        'driver_id' => $driver->id, 'enabled' => true,
    ]);
    $project->agents()->attach($be->id);
    AgentTrackerIdentity::create([
        'agent_id' => $be->id, 'tracker_config_id' => $tracker->id,
        'email' => 'be@x.com', 'api_token' => 'be-tok', 'account_id' => $beAccountId,
    ]);

    return $project;
}

function makeIncomingTask(string $assigneeAccountId): TaskItem
{
    return new TaskItem(
        id: 'TODO-1', projectId: 'TODO', title: 'Add filter', description: 'd',
        type: '', priority: '', assignee: '', status: '', changeFingerprint: 'fp',
        comments: [], tracker: 'jira', assigneeAccountId: $assigneeAccountId,
    );
}

it('routes a task assigned to a worker agent into single-role mode (skips PM)', function (): void {
    Queue::fake();
    $project = setupBackendOnlyProject(beAccountId: 'be-acc');

    $run = makeOrchestratorForSingleRole()
        ->startForTask(makeIncomingTask('be-acc'), returned: false, project: $project);

    expect($run->status)->toBe(Run::STATUS_RUNNING);
    expect(TaskRun::where('run_id', $run->id)->count())->toBe(1);
    $tr = TaskRun::where('run_id', $run->id)->first();
    expect($tr->role)->toBe(Role::Backend->value);
    Queue::assertPushed(RunAgentTask::class, 1);
});

it('falls back to PM flow when assignee maps to no agent on the project', function (): void {
    Queue::fake();
    $project = setupBackendOnlyProject(beAccountId: 'be-acc');
    // Add a PM agent so the PM-flow can run
    $driver = AiDriver::where('name', 'd')->first();
    $pm = AgentModel::create([
        'name' => 'pm', 'role' => Role::ProjectManager->value, 'skill' => 'plan',
        'class_override' => ProjectManagerAgent::class,
        'driver_id' => $driver->id, 'enabled' => true,
    ]);
    $project->agents()->attach($pm->id);

    // Build an orchestrator whose PM returns a single-task plan.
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
    $runner = new FakeCommandRunner;
    $worktrees = new WorktreeManager($runner);
    $orchestrator = new Orchestrator(
        new AgentFactory($registry),
        new ProjectResolver,
        new PromptComposer,
        stubTrackerForSingleRole(),
        new DependencyChecker,
        $worktrees,
        new BranchNamer,
        new MergedWorktreeCleaner($runner, $worktrees),
    );

    // assigneeAccountId = '' (unassigned / service / unknown) → PM flow.
    $run = $orchestrator->startForTask(makeIncomingTask(''), returned: false, project: $project);

    expect(TaskRun::where('run_id', $run->id)->count())->toBe(1);
    expect($run->plan)->not->toBeNull();
});

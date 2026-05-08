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
use App\Models\AgentMessage;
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

function makeStubTrackerRegistry(): TrackerRegistry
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

function makePmProject(): Project
{
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'TODO']);
    ProjectPath::create(['project_id' => $project->id, 'path' => sys_get_temp_dir(), 'is_default' => true]);
    $driver = AiDriver::create(['name' => 'd', 'transport' => 'cli', 'binary' => '/bin/echo', 'enabled' => true]);
    $pm = AgentModel::create([
        'name' => 'pm',
        'role' => Role::ProjectManager->value,
        'skill' => 'plan',
        'class_override' => ProjectManagerAgent::class,
        'driver_id' => $driver->id,
        'enabled' => true,
    ]);
    $project->agents()->attach($pm->id);

    return $project;
}

function makeOrchestratorWithPmResponse(string $pmJson): Orchestrator
{
    $registry = new class($pmJson) implements ProviderRegistry
    {
        public function __construct(private readonly string $pmJson) {}

        public function resolve(?string $driverName = null): LlmDriver
        {
            return new FakeLlmDriver(responses: [$this->pmJson], name: 'fake-pm');
        }
    };

    $runner = new FakeCommandRunner;
    $worktrees = new WorktreeManager($runner);

    return new Orchestrator(
        new AgentFactory($registry),
        new ProjectResolver,
        new PromptComposer,
        makeStubTrackerRegistry(),
        new DependencyChecker,
        $worktrees,
        new BranchNamer,
        new MergedWorktreeCleaner($runner, $worktrees),
    );
}

function makeTaskItem(string $id = 'TODO-1'): TaskItem
{
    return new TaskItem(
        id: $id,
        projectId: 'TODO',
        title: 'Add filter',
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

it('creates a Run scoped to the project and persists the payload', function (): void {
    Queue::fake();
    $project = makePmProject();

    $orchestrator = makeOrchestratorWithPmResponse(
        json_encode(['action' => 'plan', 'plan' => [['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd']]])
    );
    $run = $orchestrator->startForTask(makeTaskItem(), returned: false, project: $project);

    expect(Run::count())->toBe(1);
    expect($run->project_id)->toBe($project->id);
    // working_dir is now a per-Run worktree path sibling to the project path.
    expect($run->working_dir)->toStartWith(sys_get_temp_dir().DIRECTORY_SEPARATOR.'.team'.DIRECTORY_SEPARATOR.'worktrees'.DIRECTORY_SEPARATOR);
    expect($run->status)->toBe(Run::STATUS_RUNNING);
});

it('persists the PM plan as TaskRun rows', function (): void {
    Queue::fake();
    $project = makePmProject();

    $json = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd'],
        ['id' => 'qa-1', 'role' => 'qa', 'title' => 'V', 'description' => 'd', 'depends_on' => ['be-1']],
    ]]);
    makeOrchestratorWithPmResponse($json)->startForTask(makeTaskItem(), false, $project);

    expect(TaskRun::count())->toBe(2);
    expect(TaskRun::where('task_id', 'qa-1')->value('depends_on'))->toBe(['be-1']);
});

it('only dispatches dependency-free subtasks initially', function (): void {
    Queue::fake();
    $project = makePmProject();

    $json = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd'],
        ['id' => 'qa-1', 'role' => 'qa', 'title' => 'V', 'description' => 'd', 'depends_on' => ['be-1']],
    ]]);
    makeOrchestratorWithPmResponse($json)->startForTask(makeTaskItem(), false, $project);

    Queue::assertPushed(RunAgentTask::class, 1);
});

it('logs the PM plan as an agent message', function (): void {
    Queue::fake();
    $project = makePmProject();

    $orchestrator = makeOrchestratorWithPmResponse(
        json_encode(['action' => 'plan', 'plan' => [['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd']]])
    );
    $run = $orchestrator->startForTask(makeTaskItem(), false, $project);

    $messages = AgentMessage::where('run_id', $run->id)->where('author', 'pm')->get();
    expect($messages)->toHaveCount(1);
    expect($messages->first()->body)->toContain('be-1');
});

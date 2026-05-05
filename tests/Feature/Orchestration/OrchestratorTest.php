<?php

declare(strict_types=1);

use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Agents\Roles\ProjectManagerAgent;
use App\AI\Contracts\LlmDriver;
use App\AI\Contracts\ProviderRegistry;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\DependencyChecker;
use App\Orchestration\Jobs\RunAgentTask;
use App\Orchestration\Orchestrator;
use App\Orchestration\PromptComposer;
use App\Support\ProjectResolver;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeLlmDriver;

function makeStubTrackerRegistry(): TrackerRegistry
{
    $tracker = new class implements TaskTracker {
        public function name(): string { return 'jira'; }
        public function searchOpenTasks(): array { return []; }
        public function getTransitions(string $taskId): array { return []; }
        public function transition(string $taskId, string $targetStatusName): void {}
        public function addComment(string $taskId, string $body, ?Role $author = null): void {}
        public function assign(string $taskId, Role $assignee, ?Role $author = null): void {}
        public function unassign(string $taskId): void {}
    };

    return new class($tracker) implements TrackerRegistry {
        public function __construct(private TaskTracker $tracker) {}
        public function get(?string $name = null): TaskTracker { return $this->tracker; }
        public function available(): array { return [$this->tracker->name()]; }
    };
}

function makeOrchestratorWithPmResponse(string $pmJson): Orchestrator
{
    $registry = new class($pmJson) implements ProviderRegistry {
        public function __construct(private readonly string $pmJson) {}
        public function resolve(?string $driverName = null): LlmDriver
        {
            return new FakeLlmDriver(responses: [$this->pmJson], name: 'fake-pm');
        }
    };

    $factory = new AgentFactory($registry, [
        'roles' => [
            Role::ProjectManager->value => ['class' => ProjectManagerAgent::class, 'system' => 'plan'],
        ],
    ]);

    $projects = new ProjectResolver(defaultPath: sys_get_temp_dir(), paths: []);

    return new Orchestrator(
        $factory,
        $projects,
        new PromptComposer,
        makeStubTrackerRegistry(),
        new DependencyChecker,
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
        changeFingerprint: '2026-05-04T10:00:00Z',
        comments: [],
        tracker: 'jira',
    );
}

it('creates a Run and persists the task payload', function (): void {
    Queue::fake();

    $json = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd'],
    ]]);

    $orchestrator = makeOrchestratorWithPmResponse($json);
    $run = $orchestrator->startForTask(makeTaskItem(), returned: false);

    expect(Run::count())->toBe(1);
    expect($run->issue_key)->toBe('TODO-1');
    expect($run->working_dir)->toBe(sys_get_temp_dir());
    expect($run->issue_payload['title'])->toBe('Add filter');
    expect($run->issue_payload['tracker'])->toBe('jira');
    expect($run->status)->toBe(Run::STATUS_RUNNING);
});

it('persists the PM plan as TaskRun rows with dependencies', function (): void {
    Queue::fake();

    $json = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd'],
        ['id' => 'fe-1', 'role' => 'frontend', 'title' => 'B', 'description' => 'd'],
        ['id' => 'qa-1', 'role' => 'qa', 'title' => 'V', 'description' => 'd', 'depends_on' => ['be-1', 'fe-1']],
    ]]);

    $orchestrator = makeOrchestratorWithPmResponse($json);
    $run = $orchestrator->startForTask(makeTaskItem(), returned: false);

    expect(TaskRun::count())->toBe(3);

    $qa = TaskRun::where('task_id', 'qa-1')->firstOrFail();
    expect($qa->depends_on)->toBe(['be-1', 'fe-1']);
    expect($qa->role)->toBe(Role::Qa->value);
    expect($qa->run_id)->toBe($run->id);
});

it('dispatches a RunAgentTask job per planned task', function (): void {
    Queue::fake();

    $json = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd'],
        ['id' => 'sec-1', 'role' => 'security', 'title' => 'audit', 'description' => 'd', 'depends_on' => ['be-1']],
    ]]);

    $orchestrator = makeOrchestratorWithPmResponse($json);
    $orchestrator->startForTask(makeTaskItem(), returned: false);

    // Only the dependency-free task is dispatched immediately; the dependent
    // task is dispatched by its upstream when it completes.
    Queue::assertPushed(RunAgentTask::class, 1);
});

it('logs the PM plan as an agent message for the discussion log', function (): void {
    Queue::fake();

    $json = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'd'],
    ]]);

    $orchestrator = makeOrchestratorWithPmResponse($json);
    $run = $orchestrator->startForTask(makeTaskItem(), returned: false);

    $messages = AgentMessage::where('run_id', $run->id)->where('author', 'pm')->get();

    expect($messages)->toHaveCount(1);
    expect($messages->first()->body)->toContain('be-1');
});

it('fails fast if the configured pm role is not a ProjectManagerAgent', function (): void {
    Queue::fake();

    $registry = new class implements ProviderRegistry {
        public function resolve(?string $driverName = null): LlmDriver
        {
            return new FakeLlmDriver(responses: ['{"action":"plan","plan":[]}']);
        }
    };
    $factory = new AgentFactory($registry, [
        'roles' => [Role::ProjectManager->value => ['system' => 'p']],
    ]);
    $orchestrator = new Orchestrator(
        $factory,
        new ProjectResolver(defaultPath: sys_get_temp_dir(), paths: []),
        new PromptComposer,
        makeStubTrackerRegistry(),
        new DependencyChecker,
    );

    $orchestrator->startForTask(makeTaskItem(), returned: false);
})->throws(RuntimeException::class, 'extend ProjectManagerAgent');

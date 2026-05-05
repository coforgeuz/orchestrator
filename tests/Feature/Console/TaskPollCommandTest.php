<?php

declare(strict_types=1);

use App\Agents\Role;
use App\Models\SeenTask;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;

it('runs a single tick against the active tracker and reports dispatches', function (): void {
    $task = new TaskItem(
        id: 'TODO-9',
        projectId: 'TODO',
        title: 'do',
        description: 'd',
        type: '', priority: '', assignee: '', status: '',
        changeFingerprint: 'fp-9',
        comments: [],
        tracker: 'jira',
    );

    $tracker = new class([$task]) implements TaskTracker {
        public function __construct(private array $tasks) {}
        public function name(): string { return 'jira'; }
        public function searchOpenTasks(): array { return $this->tasks; }
        public function getTransitions(string $taskId): array { return []; }
        public function transition(string $taskId, string $targetStatusName): void {}
        public function addComment(string $taskId, string $body, ?Role $author = null): void {}
        public function assign(string $taskId, Role $assignee, ?Role $author = null): void {}
        public function unassign(string $taskId): void {}
    };

    $registry = new class($tracker) implements TrackerRegistry {
        public function __construct(private TaskTracker $tracker) {}
        public function get(?string $name = null): TaskTracker { return $this->tracker; }
        public function available(): array { return [$this->tracker->name()]; }
    };

    $orchestrator = new class implements TaskOrchestrator {
        public array $calls = [];
        public function startForTask(TaskItem $task, bool $returned): \App\Models\Run
        {
            $this->calls[] = $task->id;
            return \App\Models\Run::create(['issue_key' => $task->id, 'working_dir' => '/tmp']);
        }
    };

    app()->instance(TrackerRegistry::class, $registry);
    app()->instance(TaskOrchestrator::class, $orchestrator);

    $this->artisan('task:poll', ['--once' => true])
        ->expectsOutputToContain('Polling tracker [jira]')
        ->expectsOutputToContain('dispatched 1 task(s).')
        ->assertExitCode(0);

    expect($orchestrator->calls)->toBe(['TODO-9']);
    expect(SeenTask::count())->toBe(1);
});

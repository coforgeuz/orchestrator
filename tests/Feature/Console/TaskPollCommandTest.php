<?php

declare(strict_types=1);

use App\Agents\Role;
use App\Models\Project;
use App\Models\Run;
use App\Models\SeenTask;
use App\Models\TrackerConfig;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskItem;

it('runs a single tick and reports dispatches', function (): void {
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira', 'enabled' => true]);
    Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'TODO', 'enabled' => true]);

    $task = new TaskItem(
        id: 'TODO-9', projectId: 'TODO', title: 'do', description: 'd',
        type: '', priority: '', assignee: '', status: '',
        changeFingerprint: 'fp-9', comments: [], tracker: 'jira',
    );

    $fakeTracker = new class([$task]) implements TaskTracker {
        public function __construct(private array $tasks) {}
        public function name(): string { return 'jira'; }
        public function searchOpenTasks(): array { return $this->tasks; }
        public function getTransitions(string $taskId): array { return []; }
        public function transition(string $taskId, string $targetStatusName): void {}
        public function addComment(string $taskId, string $body, ?Role $author = null): void {}
        public function assign(string $taskId, Role $assignee, ?Role $author = null): void {}
        public function unassign(string $taskId): void {}
        public function removeLabels(string $taskId, array $labels): void {}
        public function isResolved(string $taskId): bool { return false; }
    };

    $registry = new class($fakeTracker) implements TrackerRegistry {
        public function __construct(private TaskTracker $tracker) {}
        public function for(Project $project): TaskTracker { return $this->tracker; }
        public function types(): array { return [$this->tracker->name()]; }
    };

    $orchestrator = new class implements TaskOrchestrator {
        public array $calls = [];
        public function startForTask(TaskItem $task, bool $returned, Project $project): Run
        {
            $this->calls[] = $task->id;
            return Run::create(['issue_key' => $task->id, 'project_id' => $project->id, 'working_dir' => '/tmp']);
        }
        public function abortRunForExternalDone(Run $run, Project $project): void {}
    };

    app()->instance(TrackerRegistry::class, $registry);
    app()->instance(TaskOrchestrator::class, $orchestrator);

    $this->artisan('task:poll', ['--once' => true, '--interval' => 1])
        ->expectsOutputToContain('dispatched 1 task(s).')
        ->assertExitCode(0);

    expect($orchestrator->calls)->toBe(['TODO-9']);
    expect(SeenTask::count())->toBe(1);
});

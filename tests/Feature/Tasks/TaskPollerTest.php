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
use App\Tasks\TaskPoller;

class FakeTracker implements TaskTracker
{
    public function __construct(public array $tasks = [], public string $name = 'jira') {}
    public function name(): string { return $this->name; }
    public function searchOpenTasks(): array { return $this->tasks; }
    public function getTransitions(string $taskId): array { return []; }
    public function transition(string $taskId, string $targetStatusName): void {}
    public function addComment(string $taskId, string $body, ?Role $author = null): void {}
    public function assign(string $taskId, Role $assignee, ?Role $author = null): void {}
    public function unassign(string $taskId): void {}
    public function removeLabels(string $taskId, array $labels): void {}
    public function isResolved(string $taskId): bool { return false; }
}

class FakeRegistry implements TrackerRegistry
{
    public function __construct(public TaskTracker $tracker) {}
    public function for(Project $project): TaskTracker { return $this->tracker; }
    public function types(): array { return [$this->tracker->name()]; }
}

class CapturingOrchestrator implements TaskOrchestrator
{
    public array $calls = [];
    public array $aborts = [];
    public function startForTask(TaskItem $task, bool $returned, Project $project): Run
    {
        $this->calls[] = ['id' => $task->id, 'returned' => $returned, 'project' => $project->name];
        return Run::create([
            'issue_key' => $task->id,
            'project_id' => $project->id,
            'working_dir' => '/tmp',
        ]);
    }
    public function abortRunForExternalDone(Run $run, Project $project): void
    {
        $this->aborts[] = ['run_id' => $run->id, 'issue_key' => $run->issue_key];
        $run->update(['status' => Run::STATUS_COMPLETED]);
    }
}

function makePollableProject(string $name = 'p'): Project
{
    $tracker = TrackerConfig::create(['name' => $name . '-t', 'type' => 'jira', 'enabled' => true]);
    return Project::create([
        'name' => $name,
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => strtoupper($name),
        'enabled' => true,
    ]);
}

function makePollerTask(string $id, string $fp): TaskItem
{
    return new TaskItem(
        id: $id, projectId: 'X', title: $id, description: 'd',
        type: '', priority: '', assignee: '', status: '',
        changeFingerprint: $fp, comments: [], tracker: 'jira',
    );
}

it('dispatches a NEW task and records its fingerprint', function (): void {
    $project = makePollableProject();
    $registry = new FakeRegistry(new FakeTracker([makePollerTask('TODO-1', 'fp-1')]));
    $orch = new CapturingOrchestrator;

    (new TaskPoller($registry, $orch))->tick();

    expect($orch->calls)->toBe([['id' => 'TODO-1', 'returned' => false, 'project' => 'p']]);
    expect(SeenTask::count())->toBe(1);
});

it('skips a task with the same fingerprint', function (): void {
    $project = makePollableProject();
    SeenTask::create(['tracker' => 'jira:' . $project->id, 'task_id' => 'TODO-1', 'change_fingerprint' => 'fp-1']);
    $registry = new FakeRegistry(new FakeTracker([makePollerTask('TODO-1', 'fp-1')]));
    $orch = new CapturingOrchestrator;

    (new TaskPoller($registry, $orch))->tick();

    expect($orch->calls)->toBe([]);
});

it('marks a re-bounced task as RETURNED when fingerprint changes', function (): void {
    $project = makePollableProject();
    SeenTask::create(['tracker' => 'jira:' . $project->id, 'task_id' => 'TODO-1', 'change_fingerprint' => 'fp-1']);
    $registry = new FakeRegistry(new FakeTracker([makePollerTask('TODO-1', 'fp-2')]));
    $orch = new CapturingOrchestrator;

    (new TaskPoller($registry, $orch))->tick();

    expect($orch->calls[0]['returned'])->toBeTrue();
});

it('iterates all enabled projects', function (): void {
    $a = makePollableProject('alpha');
    $b = makePollableProject('beta');
    // Both projects share the same fake tracker — verify the poller polls each.
    $registry = new FakeRegistry(new FakeTracker([makePollerTask('TODO-1', 'fp')]));
    $orch = new CapturingOrchestrator;

    (new TaskPoller($registry, $orch))->tick();

    expect(count($orch->calls))->toBe(2);
    expect(array_column($orch->calls, 'project'))->toBe(['alpha', 'beta']);
});

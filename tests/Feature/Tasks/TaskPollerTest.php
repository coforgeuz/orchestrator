<?php

declare(strict_types=1);

use App\Agents\Role;
use App\Models\Run;
use App\Models\SeenTask;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Tasks\Contracts\TaskTracker;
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
}

class CapturingOrchestrator implements TaskOrchestrator
{
    public array $calls = [];

    public function startForTask(TaskItem $task, bool $returned): Run
    {
        $this->calls[] = ['id' => $task->id, 'tracker' => $task->tracker, 'returned' => $returned];
        return Run::create(['issue_key' => $task->id, 'working_dir' => '/tmp']);
    }
}

function makeTaskItemFor(string $id, string $fingerprint, string $tracker = 'jira'): TaskItem
{
    return new TaskItem(
        id: $id,
        projectId: strtoupper(explode('-', $id)[0] ?? ''),
        title: "task {$id}",
        description: 'd',
        type: '', priority: '', assignee: '', status: '',
        changeFingerprint: $fingerprint,
        comments: [],
        tracker: $tracker,
    );
}

it('dispatches a NEW task and records its fingerprint scoped to the tracker', function (): void {
    $tracker = new FakeTracker([makeTaskItemFor('TODO-1', 'fp-1')]);
    $orch = new CapturingOrchestrator;

    (new TaskPoller($tracker, $orch))->tick();

    expect($orch->calls)->toBe([['id' => 'TODO-1', 'tracker' => 'jira', 'returned' => false]]);
    $row = SeenTask::where(['tracker' => 'jira', 'task_id' => 'TODO-1'])->first();
    expect($row->change_fingerprint)->toBe('fp-1');
});

it('skips a task we have already processed at the same fingerprint', function (): void {
    SeenTask::create(['tracker' => 'jira', 'task_id' => 'TODO-1', 'change_fingerprint' => 'fp-1']);
    $tracker = new FakeTracker([makeTaskItemFor('TODO-1', 'fp-1')]);
    $orch = new CapturingOrchestrator;

    (new TaskPoller($tracker, $orch))->tick();

    expect($orch->calls)->toBe([]);
});

it('marks a re-bounced task as RETURNED when its fingerprint moves', function (): void {
    SeenTask::create(['tracker' => 'jira', 'task_id' => 'TODO-1', 'change_fingerprint' => 'fp-1']);
    $tracker = new FakeTracker([makeTaskItemFor('TODO-1', 'fp-2')]);
    $orch = new CapturingOrchestrator;

    (new TaskPoller($tracker, $orch))->tick();

    expect($orch->calls)->toBe([['id' => 'TODO-1', 'tracker' => 'jira', 'returned' => true]]);
    expect(SeenTask::where(['tracker' => 'jira', 'task_id' => 'TODO-1'])->value('change_fingerprint'))
        ->toBe('fp-2');
});

it('treats the same task id as separate across different trackers', function (): void {
    SeenTask::create(['tracker' => 'jira', 'task_id' => 'TODO-1', 'change_fingerprint' => 'fp-1']);
    $tracker = new FakeTracker(
        tasks: [makeTaskItemFor('TODO-1', 'fp-1', 'trello')],
        name: 'trello',
    );
    $orch = new CapturingOrchestrator;

    (new TaskPoller($tracker, $orch))->tick();

    // The Jira-side seen row must NOT block a Trello-side new task with the same id.
    expect($orch->calls)->toBe([['id' => 'TODO-1', 'tracker' => 'trello', 'returned' => false]]);
});

it('returns the count of dispatches', function (): void {
    SeenTask::create(['tracker' => 'jira', 'task_id' => 'TODO-1', 'change_fingerprint' => 'same']);
    $tracker = new FakeTracker([
        makeTaskItemFor('TODO-1', 'same'),
        makeTaskItemFor('TODO-2', 'whatever'),
    ]);

    $count = (new TaskPoller($tracker, new CapturingOrchestrator))->tick();

    expect($count)->toBe(1);
});

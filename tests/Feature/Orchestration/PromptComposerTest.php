<?php

declare(strict_types=1);

use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\PromptComposer;
use App\Tasks\TaskComment;
use App\Tasks\TaskItem;

function makeItem(array $overrides = []): TaskItem
{
    return new TaskItem(
        id: $overrides['id'] ?? 'TODO-1',
        projectId: $overrides['projectId'] ?? 'TODO',
        title: $overrides['title'] ?? 'Add filter',
        description: $overrides['description'] ?? 'detail',
        type: $overrides['type'] ?? 'Story',
        priority: $overrides['priority'] ?? 'Medium',
        assignee: $overrides['assignee'] ?? 'Sue',
        status: 'To Do',
        changeFingerprint: '',
        comments: $overrides['comments'] ?? [],
        tracker: $overrides['tracker'] ?? 'jira',
    );
}

beforeEach(function (): void {
    $this->composer = new PromptComposer;
    $this->item = makeItem();
});

it('frames a NEW task prompt for the PM', function (): void {
    $prompt = $this->composer->forProjectManager($this->item, returned: false);

    expect($prompt)->toContain('just entered the open queue');
    expect($prompt)->toContain('TODO-1');
    expect($prompt)->toContain('Add filter');
    expect($prompt)->toContain('detail');
    expect($prompt)->toContain('(no new comments)');
});

it('frames a RETURNED task prompt for the PM and surfaces comment text', function (): void {
    $item = makeItem([
        'id'       => 'TODO-2',
        'title'    => 'Fix bug',
        'comments' => [
            new TaskComment('R', '2026-05-04T01:00:00.000+0000', 'please fix Y'),
        ],
    ]);

    $prompt = $this->composer->forProjectManager($item, returned: true);

    expect($prompt)->toContain('RETURNED to the open queue');
    expect($prompt)->toContain('please fix Y');
});

it('builds a worker prompt with subtask details and no-deps placeholder', function (): void {
    $run = Run::create(['issue_key' => 'TODO-1', 'working_dir' => '/tmp']);
    $task = TaskRun::create([
        'run_id'      => $run->id,
        'task_id'     => 'be-1',
        'role'        => 'backend',
        'title'       => 'Add endpoint',
        'description' => 'Add /tasks endpoint',
        'depends_on'  => [],
    ]);

    $prompt = $this->composer->forWorker($this->item, $run, $task);

    expect($prompt)->toContain('Working directory: /tmp');
    expect($prompt)->toContain('Add endpoint');
    expect($prompt)->toContain('(no upstream dependencies)');
});

it('includes a team-status block listing every sibling and marks the current subtask', function (): void {
    $run = Run::create(['issue_key' => 'TODO-1', 'working_dir' => '/tmp']);
    TaskRun::create([
        'run_id'      => $run->id,
        'task_id'     => 'be-1',
        'role'        => 'backend',
        'title'       => 'API',
        'description' => 'do',
        'depends_on'  => [],
        'status'      => TaskRun::STATUS_COMPLETED,
        'output'      => 'done',
        'finished_at' => now()->subMinute(),
    ]);
    $fe = TaskRun::create([
        'run_id'      => $run->id,
        'task_id'     => 'fe-1',
        'role'        => 'frontend',
        'title'       => 'UI',
        'description' => 'do',
        'depends_on'  => ['be-1'],
        'status'      => TaskRun::STATUS_PENDING,
    ]);

    $prompt = $this->composer->forWorker($this->item, $run, $fe);

    expect($prompt)->toContain('Team status');
    expect($prompt)->toContain('- be-1 (backend): completed');
    expect($prompt)->toContain('- fe-1 (frontend): pending  ← you are here');
});

it('inlines completed upstream output for a worker prompt', function (): void {
    $run = Run::create(['issue_key' => 'TODO-1', 'working_dir' => '/tmp']);
    TaskRun::create([
        'run_id'      => $run->id,
        'task_id'     => 'be-1',
        'role'        => 'backend',
        'title'       => 'API',
        'description' => 'do',
        'depends_on'  => [],
        'status'      => TaskRun::STATUS_COMPLETED,
        'output'      => 'BACKEND DONE: endpoint added',
        'finished_at' => now()->subMinute(),
    ]);
    $qa = TaskRun::create([
        'run_id'      => $run->id,
        'task_id'     => 'qa-1',
        'role'        => 'qa',
        'title'       => 'verify',
        'description' => 'check',
        'depends_on'  => ['be-1'],
    ]);

    $prompt = $this->composer->forWorker($this->item, $run, $qa);

    expect($prompt)->toContain('## be-1 (backend) — API');
    expect($prompt)->toContain('BACKEND DONE: endpoint added');
});

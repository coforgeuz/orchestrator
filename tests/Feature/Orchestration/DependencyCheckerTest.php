<?php

declare(strict_types=1);

use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\DependencyChecker;

beforeEach(function (): void {
    $this->checker = new DependencyChecker;
    $this->run = Run::create(['issue_key' => 'X-1', 'working_dir' => '/tmp']);
});

it('treats a task with no declared dependencies as ready', function (): void {
    $task = TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'be-1',
        'role'        => 'backend',
        'title'       => 't',
        'description' => 'd',
        'depends_on'  => [],
    ]);

    expect($this->checker->isReady($task))->toBeTrue();
});

it('blocks when a declared dependency is still pending', function (): void {
    TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'be-1',
        'role'        => 'backend',
        'title'       => 'A',
        'description' => 'd',
        'status'      => TaskRun::STATUS_PENDING,
    ]);
    $qa = TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'qa-1',
        'role'        => 'qa',
        'title'       => 'V',
        'description' => 'd',
        'depends_on'  => ['be-1'],
    ]);

    expect($this->checker->isReady($qa))->toBeFalse();
});

it('unblocks when every dependency has completed', function (): void {
    TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'be-1',
        'role'        => 'backend',
        'title'       => 'A',
        'description' => 'd',
        'status'      => TaskRun::STATUS_COMPLETED,
    ]);
    TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'fe-1',
        'role'        => 'frontend',
        'title'       => 'B',
        'description' => 'd',
        'status'      => TaskRun::STATUS_COMPLETED,
    ]);
    $qa = TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'qa-1',
        'role'        => 'qa',
        'title'       => 'V',
        'description' => 'd',
        'depends_on'  => ['be-1', 'fe-1'],
    ]);

    expect($this->checker->isReady($qa))->toBeTrue();
});

it('blocks when a dependency has failed (does not run on shaky upstream)', function (): void {
    TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'be-1',
        'role'        => 'backend',
        'title'       => 'A',
        'description' => 'd',
        'status'      => TaskRun::STATUS_FAILED,
    ]);
    $qa = TaskRun::create([
        'run_id'      => $this->run->id,
        'task_id'     => 'qa-1',
        'role'        => 'qa',
        'title'       => 'V',
        'description' => 'd',
        'depends_on'  => ['be-1'],
    ]);

    expect($this->checker->isReady($qa))->toBeFalse();
});

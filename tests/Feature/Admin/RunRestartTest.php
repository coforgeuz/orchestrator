<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\Run;
use App\Models\TrackerConfig;
use App\Models\User;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Tasks\TaskItem;

function makeAdminForRestart(): User
{
    return User::create([
        'name' => 'Admin',
        'email' => 'admin-restart-'.uniqid().'@example.test',
        'password' => 'secret',
    ]);
}

function makeRunFor(Project $project, string $status, array $payload = []): Run
{
    return Run::create([
        'issue_key' => $payload['id'] ?? 'KAN-'.uniqid(),
        'project_id' => $project->id,
        'working_dir' => '/tmp/whatever',
        'status' => $status,
        'issue_payload' => $payload + [
            'id' => 'KAN-1',
            'projectId' => 'KAN',
            'title' => 'Do the thing',
            'description' => 'a desc',
            'type' => 'Task',
            'priority' => 'Medium',
            'assignee' => 'svc',
            'tracker' => 'jira',
            'comments' => [],
            'labels' => ['backend'],
            'assigneeAccountId' => 'acct-1',
        ],
    ]);
}

function fakeOrchestrator(callable $onStart): TaskOrchestrator
{
    return new class($onStart) implements TaskOrchestrator
    {
        public function __construct(private $onStart) {}

        public function startForTask(TaskItem $task, bool $returned, Project $project): Run
        {
            return ($this->onStart)($task, $returned, $project);
        }

        public function abortRunForExternalDone(Run $run, Project $project): void {}
    };
}

function makeProject(): Project
{
    $tracker = TrackerConfig::create(['name' => 't-'.uniqid(), 'type' => 'jira']);

    return Project::create([
        'name' => 'p-'.uniqid(),
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'KAN',
    ]);
}

it('restarts a completed run by creating a fresh Run via the orchestrator', function (): void {
    $project = makeProject();
    $oldRun = makeRunFor($project, Run::STATUS_COMPLETED);

    $captured = null;
    $this->app->instance(TaskOrchestrator::class, fakeOrchestrator(
        function (TaskItem $task, bool $returned, Project $p) use (&$captured, $project): Run {
            $captured = ['task' => $task, 'returned' => $returned, 'project_id' => $p->id];

            return Run::create([
                'issue_key' => $task->id,
                'project_id' => $project->id,
                'working_dir' => '/tmp/new',
                'status' => Run::STATUS_RUNNING,
                'issue_payload' => ['id' => $task->id],
            ]);
        }
    ));

    $newRunId = Run::query()->max('id') + 1;

    $this->actingAs(makeAdminForRestart())
        ->post(route('admin.runs.restart', $oldRun))
        ->assertRedirect(route('admin.runs.show', $newRunId));

    expect($captured['returned'])->toBeFalse();
    expect($captured['project_id'])->toBe($project->id);
    expect($captured['task']->id)->toBe('KAN-1');
    // labels + assigneeAccountId must survive the round trip so worker
    // routing lands on the same agent the prior attempt resolved.
    expect($captured['task']->labels)->toBe(['backend']);
    expect($captured['task']->assigneeAccountId)->toBe('acct-1');

    expect(Run::find($oldRun->id)->status)->toBe(Run::STATUS_COMPLETED);
});

it('refuses to restart a non-terminal run', function (): void {
    $project = makeProject();
    $run = makeRunFor($project, Run::STATUS_RUNNING);

    $this->app->instance(TaskOrchestrator::class, fakeOrchestrator(
        fn (): Run => throw new RuntimeException('orchestrator must not be called')
    ));

    $this->actingAs(makeAdminForRestart())
        ->post(route('admin.runs.restart', $run))
        ->assertRedirect();

    expect(session('error'))->toContain('stop it before restarting');
});

it('flashes an error when the orchestrator throws', function (): void {
    $project = makeProject();
    $run = makeRunFor($project, Run::STATUS_FAILED);

    $this->app->instance(TaskOrchestrator::class, fakeOrchestrator(
        fn (): Run => throw new RuntimeException('boom')
    ));

    $this->actingAs(makeAdminForRestart())
        ->post(route('admin.runs.restart', $run))
        ->assertRedirect();

    expect(session('error'))->toContain('boom');
});

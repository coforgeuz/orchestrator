<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Agents\AgentFactory;
use App\Agents\Roles\ProjectManagerAgent;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Orchestration\Jobs\RunAgentTask;
use App\Support\AiTeamLog;
use App\Support\ProjectResolver;
use App\Tasks\TaskItem;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Coordinates the full per-issue execution: resolve the working directory,
 * run the PM synchronously to get a plan, persist the plan as TaskRun
 * rows, and dispatch the worker jobs. Each worker self-checks its
 * dependencies via RunAgentTask, so the orchestrator never has to do
 * topological scheduling itself.
 */
final class Orchestrator implements TaskOrchestrator
{
    public function __construct(
        private readonly AgentFactory $agents,
        private readonly ProjectResolver $projects,
        private readonly PromptComposer $prompts,
    ) {}

    public function startForTask(TaskItem $task, bool $returned): Run
    {
        $workingDir = $this->projects->resolve($task->projectId);

        AiTeamLog::info('[ai-team] run starting', [
            'tracker'     => $task->tracker,
            'issue_key'   => $task->id,
            'project_id'  => $task->projectId,
            'title'       => $task->title,
            'returned'    => $returned,
            'working_dir' => $workingDir,
        ]);

        $run = Run::create([
            'issue_key'     => $task->id,
            'working_dir'   => $workingDir,
            'issue_payload' => [
                'id'          => $task->id,
                'projectId'   => $task->projectId,
                'title'       => $task->title,
                'description' => $task->description,
                'type'        => $task->type,
                'priority'    => $task->priority,
                'assignee'    => $task->assignee,
                'tracker'     => $task->tracker,
                'comments'    => array_map(
                    static fn ($c): array => [
                        'author'    => $c->author,
                        'createdAt' => $c->createdAt,
                        'body'      => $c->body,
                    ],
                    $task->comments,
                ),
            ],
            'status' => Run::STATUS_RUNNING,
        ]);

        $pm = $this->agents->make('pm');
        if (! $pm instanceof ProjectManagerAgent) {
            throw new RuntimeException('Configured pm role must extend ProjectManagerAgent.');
        }

        AiTeamLog::info('[ai-team] PM planning', [
            'run_id'    => $run->id,
            'issue_key' => $task->id,
            'driver'    => $pm->driverName(),
        ]);

        $items = $pm->plan(
            $this->prompts->forProjectManager($task, $returned),
            $workingDir,
        );

        AiTeamLog::info('[ai-team] PM produced plan', [
            'run_id'     => $run->id,
            'issue_key'  => $task->id,
            'task_count' => count($items),
            'tasks'      => array_map(
                static fn ($i): array => [
                    'task_id'    => $i->id,
                    'role'       => $i->role,
                    'title'      => $i->title,
                    'depends_on' => $i->dependsOn,
                ],
                $items,
            ),
        ]);

        DB::transaction(function () use ($run, $items): void {
            $run->update(['plan' => array_map(static fn ($i) => $i->toArray(), $items)]);

            foreach ($items as $item) {
                TaskRun::create([
                    'run_id'      => $run->id,
                    'task_id'     => $item->id,
                    'role'        => $item->role,
                    'title'       => $item->title,
                    'description' => $item->description,
                    'depends_on'  => $item->dependsOn,
                ]);
            }

            AgentMessage::create([
                'run_id' => $run->id,
                'author' => 'pm',
                'body'   => 'Plan: ' . json_encode($run->plan, JSON_PRETTY_PRINT),
            ]);
        });

        foreach ($run->tasks()->get() as $taskRun) {
            AiTeamLog::info('[ai-team] PM delegated subtask', [
                'run_id'      => $run->id,
                'issue_key'   => $run->issue_key,
                'task_run_id' => $taskRun->id,
                'task_id'     => $taskRun->task_id,
                'role'        => $taskRun->role,
                'title'       => $taskRun->title,
                'depends_on'  => $taskRun->depends_on,
            ]);

            RunAgentTask::dispatch($taskRun->id);
        }

        return $run->refresh();
    }
}

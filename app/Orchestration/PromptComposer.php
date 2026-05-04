<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Models\Run;
use App\Models\TaskRun;
use App\Tasks\TaskItem;

/**
 * Single source of truth for the prompt each agent sees. Keeping this
 * out of the agents and the orchestrator gives us one place to evolve
 * prompt shape and one obvious place to test it.
 */
final class PromptComposer
{
    /**
     * Task payload the PM sees. Returned-vs-new framing comes from the
     * caller checking SeenIssue state before the run starts.
     */
    public function forProjectManager(TaskItem $item, bool $returned): string
    {
        $intro = $returned
            ? "This {$item->tracker} task was previously worked on and has been RETURNED to the open queue. "
              . 'Reviewer feedback is in the comments below — read them and address what is requested.'
            : "You are picking up a {$item->tracker} task that just entered the open queue.";

        $comments = $item->comments === []
            ? '(no comments)'
            : implode("\n", array_map(
                static fn ($c): string => "- [{$c->createdAt}] {$c->author}: {$c->body}",
                $item->comments,
            ));

        return <<<PROMPT
            {$intro}

            Tracker: {$item->tracker}
            ID: {$item->id}
            Type: {$item->type}
            Priority: {$item->priority}
            Assignee: {$item->assignee}
            Title: {$item->title}

            Description:
            {$item->description}

            Comments (oldest first — reviewer feedback lives here):
            {$comments}
            PROMPT;
    }

    /**
     * Worker prompt for backend/frontend/qa. Includes the task context,
     * the worker's specific subtask, and any output from upstream task_runs
     * the worker depends on so the discussion is real.
     */
    public function forWorker(TaskItem $item, Run $run, TaskRun $task): string
    {
        $upstream = $this->upstreamSummary($run, $task);

        return <<<PROMPT
            Task: {$item->id} — {$item->title}
            Working directory: {$run->working_dir}

            Your subtask ({$task->task_id}, role={$task->role}):
            Title: {$task->title}
            Description:
            {$task->description}

            Upstream agent output you can rely on:
            {$upstream}

            Original task context:
            {$item->description}
            PROMPT;
    }

    private function upstreamSummary(Run $run, TaskRun $task): string
    {
        $deps = $task->depends_on ?? [];
        if ($deps === []) {
            return '(no upstream dependencies)';
        }

        $upstream = $run->tasks()
            ->whereIn('task_id', $deps)
            ->orderBy('finished_at')
            ->get();

        if ($upstream->isEmpty()) {
            return '(upstream tasks have not produced output yet)';
        }

        return $upstream
            ->map(fn (TaskRun $u): string => "## {$u->task_id} ({$u->role}) — {$u->title}\n" . trim((string) $u->output))
            ->implode("\n\n");
    }
}

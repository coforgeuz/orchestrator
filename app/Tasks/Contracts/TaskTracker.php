<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Tasks\TaskItem;

/**
 * Generic task-tracker port. Adapters for Jira, Trello, ClickUp, and any
 * future service implement this so the orchestrator and poller never
 * depend on a specific provider.
 *
 * Adapters:
 *  - searchOpenTasks    : returns the "ready to work" set, however the
 *                         tracker spells that (Jira "To Do" + assignee,
 *                         Trello "Up Next" list, ClickUp "open" + assignee, etc.)
 *  - getTransitions     : machine-readable list of allowed status moves
 *                         from the task's current state
 *  - transition         : move a task to a status by display name
 *                         (case-insensitive)
 *  - addComment         : append a plain-text comment
 *  - unassign           : clear the assignee on the task
 */
interface TaskTracker
{
    public function name(): string;

    /**
     * @return list<TaskItem>
     */
    public function searchOpenTasks(): array;

    /**
     * @return list<array{id: string, name: string}>
     */
    public function getTransitions(string $taskId): array;

    public function transition(string $taskId, string $targetStatusName): void;

    public function addComment(string $taskId, string $body): void;

    public function unassign(string $taskId): void;
}

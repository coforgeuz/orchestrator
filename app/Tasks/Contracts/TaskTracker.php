<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Agents\Role;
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
 *  - addComment         : append a plain-text comment, optionally as a
 *                         specific agent role (so the comment shows up
 *                         under that agent's tracker account)
 *  - assign             : hand the task off to a specific agent role
 *                         (the next agent in the DAG)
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

    /**
     * Post a comment. If $author is provided and the tracker has
     * credentials configured for that role, the comment is posted as
     * that agent's tracker account; otherwise it falls back to the
     * service account.
     */
    public function addComment(string $taskId, string $body, ?Role $author = null): void;

    /**
     * Assign the task to $assignee. When $author is provided, the API
     * call is made from that agent's tracker account so the activity
     * log shows them as the assigner; otherwise the service account
     * is used. Trackers that don't have an identity configured for
     * $assignee should log and skip rather than throw — assignment
     * is best-effort and must never break the run.
     */
    public function assign(string $taskId, Role $assignee, ?Role $author = null): void;

    public function unassign(string $taskId): void;

    /**
     * List tracker-side projects the configured workspace credentials can
     * see. Used by the admin UI to populate the project-key dropdown when
     * creating/editing an ai-team project, so operators don't have to
     * remember the key by hand. Trackers that don't expose a project
     * listing should return an empty list — the UI falls back to manual
     * entry in that case.
     *
     * @return list<array{key: string, name: string}>
     */
    public function listProjects(): array;

    /**
     * Remove the given labels/tags from the task. Best-effort: trackers
     * that don't support labels, or that error on a missing label, must
     * log and continue rather than throw — finalisation must never fail
     * the run over a label-cleanup step.
     *
     * @param  list<string>  $labels  case-sensitive label names to drop
     */
    public function removeLabels(string $taskId, array $labels): void;

    /**
     * Whether the task has been moved into a terminal/"done"-category
     * state (Jira's `statusCategory.key === 'done'`, ClickUp's closed
     * statuses, Trello's archived list, etc.). The poller uses this to
     * detect paused runs whose ticket the human has resolved manually
     * so we can clean up labels/assignee on our side.
     */
    public function isResolved(string $taskId): bool;
}

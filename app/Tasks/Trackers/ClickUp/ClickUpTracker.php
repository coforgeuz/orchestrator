<?php

declare(strict_types=1);

namespace App\Tasks\Trackers\ClickUp;

use App\Agents\Role;
use App\Tasks\Contracts\TaskTracker;
use RuntimeException;

/**
 * Stub adapter — fill in with calls to https://api.clickup.com/api/v2/.
 * Mapping notes:
 *  - searchOpenTasks    → GET /list/{listId}/task?statuses[]=open&assignees[]=me
 *  - getTransitions     → list statuses defined on the list/space
 *  - transition         → PUT /task/{taskId} body={status: name}
 *  - addComment         → POST /task/{taskId}/comment body={comment_text}
 *
 * Map TaskItem fields:
 *  - id                = task.id
 *  - projectId         = list.id (used by ProjectResolver)
 *  - status            = task.status.status
 *  - changeFingerprint = task.date_updated when task.status_changed_at differs
 *  - comments          = GET /task/{taskId}/comment
 */
final class ClickUpTracker implements TaskTracker
{
    public function name(): string
    {
        return 'clickup';
    }

    public function searchOpenTasks(): array
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function getTransitions(string $taskId): array
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function transition(string $taskId, string $targetStatusName): void
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function addComment(string $taskId, string $body, ?Role $author = null): void
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function assign(string $taskId, Role $assignee, ?Role $author = null): void
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function unassign(string $taskId): void
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function removeLabels(string $taskId, array $labels): void
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function isResolved(string $taskId): bool
    {
        throw new RuntimeException('ClickUpTracker is not implemented yet.');
    }

    public function listProjects(): array
    {
        return [];
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Trackers\Trello;

use App\Agents\Role;
use App\Tasks\Contracts\TaskTracker;
use RuntimeException;

/**
 * Stub adapter — fill in with calls to https://api.trello.com/1/.
 * Mapping notes:
 *  - searchOpenTasks    → GET /boards/{boardId}/cards filtered to a
 *                         "Up Next" / "To Do" list and assigned member.
 *  - getTransitions     → list of lists on the board (Trello's columns
 *                         are its statuses).
 *  - transition         → PUT /cards/{id}/idList to the target list id.
 *  - addComment         → POST /cards/{id}/actions/comments.
 *
 * Map TaskItem fields:
 *  - id                = card id
 *  - projectId         = boardId (used by ProjectResolver)
 *  - status            = list name
 *  - changeFingerprint = card.dateLastActivity
 *  - comments          = card.actions where type='commentCard'
 */
final class TrelloTracker implements TaskTracker
{
    public function name(): string
    {
        return 'trello';
    }

    public function searchOpenTasks(): array
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function getTransitions(string $taskId): array
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function transition(string $taskId, string $targetStatusName): void
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function addComment(string $taskId, string $body, ?Role $author = null): void
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function assign(string $taskId, Role $assignee, ?Role $author = null): void
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function unassign(string $taskId): void
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function removeLabels(string $taskId, array $labels): void
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function isResolved(string $taskId): bool
    {
        throw new RuntimeException('TrelloTracker is not implemented yet.');
    }

    public function listProjects(): array
    {
        return [];
    }
}

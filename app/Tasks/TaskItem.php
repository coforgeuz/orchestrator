<?php

declare(strict_types=1);

namespace App\Tasks;

/**
 * Tracker-agnostic representation of an actionable task. Each tracker
 * adapter maps its native API response to this shape so the orchestrator,
 * agents, and polling layer never know which tracker produced it.
 *
 * - id                : tracker-specific identifier (e.g. "TODO-1", trello card id, clickup task id)
 * - projectId         : tracker-specific grouping used by ProjectResolver
 *                       (Jira project key, Trello board id, ClickUp list id)
 * - changeFingerprint : opaque string that changes whenever the task has
 *                       meaningfully changed status. The poller compares
 *                       it against the last-seen value to decide whether
 *                       to re-run the task. Each tracker fills it from
 *                       whatever native field captures status churn:
 *                         Jira    → statuscategorychangedate
 *                         Trello  → dateLastActivity
 *                         ClickUp → status_changed_at
 * - tracker           : adapter name, useful for logging and dispatching
 *                       tracker-specific finalisation logic.
 */
final class TaskItem
{
    /**
     * @param  list<TaskComment>  $comments
     * @param  list<string>       $labels  tracker-level labels/tags
     *                                     (Jira labels, ClickUp tags, …)
     *                                     used for agent classification.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $projectId,
        public readonly string $title,
        public readonly string $description,
        public readonly string $type,
        public readonly string $priority,
        public readonly string $assignee,
        public readonly string $status,
        public readonly string $changeFingerprint,
        public readonly array $comments,
        public readonly string $tracker,
        public readonly string $assigneeAccountId = '',
        public readonly array $labels = [],
    ) {}
}

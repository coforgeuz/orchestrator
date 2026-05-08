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
     * @param  list<string>  $labels  tracker-level labels/tags
     *                                (Jira labels, ClickUp tags, …)
     *                                used for agent classification.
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

    /**
     * Rebuild a TaskItem from a Run's stored issue_payload — used by Restart
     * (controller) and by RunAgentTask when it reconstructs the prompt's
     * source task. status / changeFingerprint aren't persisted on the payload
     * (they're tracker-side liveness fields), so they come back as empty
     * strings; nothing in the orchestrator's resume paths reads them.
     *
     * @param  array<string,mixed>  $p
     */
    public static function fromIssuePayload(array $p): self
    {
        return new self(
            id: (string) ($p['id'] ?? ''),
            projectId: (string) ($p['projectId'] ?? ''),
            title: (string) ($p['title'] ?? ''),
            description: (string) ($p['description'] ?? ''),
            type: (string) ($p['type'] ?? ''),
            priority: (string) ($p['priority'] ?? ''),
            assignee: (string) ($p['assignee'] ?? ''),
            status: '',
            changeFingerprint: '',
            comments: array_map(
                static fn (array $c): TaskComment => new TaskComment(
                    author: (string) ($c['author'] ?? ''),
                    createdAt: (string) ($c['createdAt'] ?? ''),
                    body: (string) ($c['body'] ?? ''),
                ),
                array_values((array) ($p['comments'] ?? [])),
            ),
            tracker: (string) ($p['tracker'] ?? 'jira'),
            assigneeAccountId: (string) ($p['assigneeAccountId'] ?? ''),
            labels: array_values(array_map(
                static fn ($l): string => (string) $l,
                (array) ($p['labels'] ?? []),
            )),
        );
    }
}

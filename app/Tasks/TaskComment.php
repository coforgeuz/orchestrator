<?php

declare(strict_types=1);

namespace App\Tasks;

/**
 * Tracker-agnostic comment value object. Jira/Trello/ClickUp adapters
 * each map their native shape onto this.
 */
final class TaskComment
{
    public function __construct(
        public readonly string $author,
        public readonly string $createdAt,
        public readonly string $body,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\GitHub;

/**
 * Pure helper that turns an issue key + summary into a safe git branch
 * name. Lives in its own class so the rule is testable without spinning
 * up a process and so it can be reused outside the GitHubService.
 */
final class BranchNamer
{
    private const MAX_LENGTH = 60;

    public function name(string $issueKey, string $summary): string
    {
        $key = strtolower(trim($issueKey));

        $slug = strtolower(trim($summary));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        $branch = $slug === '' ? $key : "{$key}-{$slug}";

        return substr($branch, 0, self::MAX_LENGTH);
    }
}

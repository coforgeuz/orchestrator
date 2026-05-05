<?php

declare(strict_types=1);

namespace App\GitHub;

use App\GitHub\Contracts\CommandRunner;
use RuntimeException;

/**
 * Wraps the git/gh shell sequence that ships a worker-agent's changes:
 * branch, commit, push, open PR, return URL. The CommandRunner port lets
 * us test this without invoking real git, and any retry/error policy is
 * confined to one place.
 */
final class GitHubService
{
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly BranchNamer $branchNamer,
    ) {}

    public function openPullRequest(
        string $workingDir,
        string $issueKey,
        string $title,
        string $body,
    ): ?string {
        $status = $this->runner->run(['git', 'status', '--porcelain'], $workingDir);

        if (trim($status['stdout']) === '') {
            return null; // nothing to commit, no PR to open
        }

        $branch = $this->branchNamer->name($issueKey, $title);

        $this->mustRun(
            ['git', 'checkout', '-b', $branch],
            $workingDir,
            'create branch',
        );

        $this->mustRun(['git', 'add', '-A'], $workingDir, 'stage changes');

        $this->mustRun(
            ['git', 'commit', '-m', "{$issueKey}: {$title}"],
            $workingDir,
            'commit changes',
        );

        $this->mustRun(
            ['git', 'push', '-u', 'origin', $branch],
            $workingDir,
            'push branch',
        );

        $pr = $this->mustRun(
            ['gh', 'pr', 'create', '--title', $title, '--body', $body],
            $workingDir,
            'gh pr create',
        );

        return trim($pr['stdout']);
    }

    private function mustRun(array $command, string $cwd, string $description): array
    {
        $result = $this->runner->run($command, $cwd);

        if ($result['exitCode'] !== 0) {
            throw new RuntimeException(sprintf(
                "Failed to %s: exit=%d stderr=%s",
                $description,
                $result['exitCode'],
                $result['stderr'],
            ));
        }

        return $result;
    }
}

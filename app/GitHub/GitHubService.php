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
        ?string $baseBranch = null,
    ): ?string {
        $status = $this->runner->run(['git', 'status', '--porcelain'], $workingDir);

        if (trim($status['stdout']) === '') {
            return null; // nothing to commit, no PR to open
        }

        $branch = $this->branchNamer->name($issueKey, $title);

        // Re-runs (a previous finalisation that failed mid-way, a paused
        // run that resumed after partial work was already committed, etc.)
        // can land here with the branch already present. Reuse it instead
        // of failing on `checkout -b`.
        $exists = $this->runner->run(
            ['git', 'rev-parse', '--verify', '--quiet', "refs/heads/{$branch}"],
            $workingDir,
        );

        if ($exists['exitCode'] === 0) {
            $this->mustRun(
                ['git', 'checkout', $branch],
                $workingDir,
                'switch to existing branch',
            );
        } else {
            $this->mustRun(
                ['git', 'checkout', '-b', $branch],
                $workingDir,
                'create branch',
            );
        }

        $this->mustRun(['git', 'add', '-A'], $workingDir, 'stage changes');

        // Skip the commit when nothing is staged — happens on idempotent
        // re-runs where the work is already committed on the branch.
        $staged = $this->runner->run(['git', 'diff', '--cached', '--quiet'], $workingDir);
        if ($staged['exitCode'] !== 0) {
            $this->mustRun(
                ['git', 'commit', '-m', "{$issueKey}: {$title}"],
                $workingDir,
                'commit changes',
            );
        }

        $this->mustRun(
            ['git', 'push', '-u', 'origin', $branch],
            $workingDir,
            'push branch',
        );

        // If a PR is already open for this branch, return its URL rather
        // than letting `gh pr create` fail with "a pull request already
        // exists".
        $existing = $this->runner->run(
            ['gh', 'pr', 'view', $branch, '--json', 'url', '-q', '.url'],
            $workingDir,
        );
        if ($existing['exitCode'] === 0 && trim($existing['stdout']) !== '') {
            return trim($existing['stdout']);
        }

        $createCommand = ['gh', 'pr', 'create', '--title', $title, '--body', $body];
        if ($baseBranch !== null && $baseBranch !== '') {
            $createCommand[] = '--base';
            $createCommand[] = $baseBranch;
        }

        $pr = $this->mustRun(
            $createCommand,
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
                'Failed to %s: exit=%d stderr=%s',
                $description,
                $result['exitCode'],
                $result['stderr'],
            ));
        }

        return $result;
    }
}

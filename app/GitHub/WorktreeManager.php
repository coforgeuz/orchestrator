<?php

declare(strict_types=1);

namespace App\GitHub;

use App\GitHub\Contracts\CommandRunner;
use App\Models\ProjectPath;
use RuntimeException;

/**
 * Creates and removes git worktrees that scope a Run to its own checkout.
 *
 * Each Run gets a directory under `.team/worktrees/` inside the canonical
 * ProjectPath:
 *   /srv/projects/foo                          → repo
 *   /srv/projects/foo/.team/worktrees/         → worktree root for that repo
 *   /srv/projects/foo/.team/worktrees/<branch> → one worktree per branch (Run)
 *
 * Because `.team/` lives inside the working tree of the main repo, we add
 * it to `.git/info/exclude` (local, untracked) so the worktree directories
 * don't show up as untracked content in the parent repo.
 *
 * Plumbing-only: no decisions about when/why a worktree should exist live
 * here; that's the caller's job.
 */
final class WorktreeManager
{
    public const ROOT_DIR_NAME = '.team/worktrees';

    public function __construct(
        private readonly CommandRunner $runner,
    ) {}

    /**
     * Ensure a worktree for $branch exists at the deterministic sibling
     * path for this ProjectPath, and return its absolute path.
     *
     * Idempotent: if the worktree directory already exists, it's reused
     * as-is (same Run re-running, e.g. after a transient failure).
     */
    public function create(ProjectPath $projectPath, string $branch): string
    {
        $repo = rtrim((string) $projectPath->path, '/');
        if ($repo === '' || ! is_dir($repo)) {
            throw new RuntimeException(
                "Cannot create worktree: project path '{$repo}' does not exist."
            );
        }

        $worktreePath = $this->pathFor($projectPath, $branch);
        $this->ensureRoot(dirname($worktreePath));
        $this->ensureLocalExclude($repo);

        // Reuse an existing checkout — covers re-runs of the same Run as
        // well as crash-recovery where the worktree survived a failure.
        if (is_dir($worktreePath)) {
            return $worktreePath;
        }

        // Branch may or may not yet exist locally. `git worktree add -B`
        // creates-or-resets the branch, but we want non-destructive
        // semantics. Branch the same way GitHubService does: check first,
        // then `worktree add` either with the existing branch or with -b.
        $exists = $this->runner->run(
            ['git', 'rev-parse', '--verify', '--quiet', "refs/heads/{$branch}"],
            $repo,
        );

        if ($exists['exitCode'] === 0) {
            $this->mustRun(
                ['git', 'worktree', 'add', $worktreePath, $branch],
                $repo,
                "create worktree for existing branch {$branch}",
            );
        } else {
            $this->mustRun(
                ['git', 'worktree', 'add', '-b', $branch, $worktreePath],
                $repo,
                "create worktree with new branch {$branch}",
            );
        }

        return $worktreePath;
    }

    /**
     * Remove a worktree previously created with create(). Best-effort: a
     * missing or already-removed worktree is not an error. Forces removal
     * so committed-but-unpushed work or untracked files don't block
     * cleanup on the happy path (caller decides whether to call this).
     */
    public function remove(string $worktreePath): void
    {
        if (! is_dir($worktreePath)) {
            return;
        }

        // `git worktree remove` must run from any repo that knows about
        // this worktree. The worktree itself does — and it's the path we
        // already have — so use it as cwd.
        $result = $this->runner->run(
            ['git', 'worktree', 'remove', '--force', $worktreePath],
            $worktreePath,
        );

        if ($result['exitCode'] !== 0) {
            // Fall back to manual cleanup so a stale registration doesn't
            // pin disk space forever. `worktree prune` removes the admin
            // record after the directory is gone.
            $this->removeDirectory($worktreePath);
            $this->runner->run(['git', 'worktree', 'prune'], dirname($worktreePath));
        }
    }

    /**
     * Deterministic worktree location for this ProjectPath + branch. Public
     * so callers (Run finalisation, debug tooling) can compute the path
     * without re-creating it.
     */
    public function pathFor(ProjectPath $projectPath, string $branch): string
    {
        $repo = rtrim((string) $projectPath->path, '/');
        $root = $this->rootFor($repo);
        $safeBranch = $this->sanitiseBranch($branch);

        return $root.DIRECTORY_SEPARATOR.$safeBranch;
    }

    private function rootFor(string $repo): string
    {
        return $repo.DIRECTORY_SEPARATOR.self::ROOT_DIR_NAME;
    }

    /**
     * Add `.team/` to the repo's local-only exclude file so the on-disk
     * worktree directories don't appear as untracked in the parent repo.
     * Local exclude is per-clone and never committed, so it doesn't
     * dirty the user's tracked `.gitignore`.
     */
    private function ensureLocalExclude(string $repo): void
    {
        $excludeFile = $repo.'/.git/info/exclude';
        if (! is_file($excludeFile)) {
            // Bare repo, submodule, or unusual layout — skip silently.
            return;
        }

        $entry = '.team/';
        $contents = (string) @file_get_contents($excludeFile);

        $lines = preg_split('/\R/', $contents) ?: [];
        foreach ($lines as $line) {
            if (trim($line) === $entry) {
                return;
            }
        }

        $append = (str_ends_with($contents, "\n") || $contents === '') ? '' : "\n";
        @file_put_contents($excludeFile, $append.$entry."\n", FILE_APPEND);
    }

    private function ensureRoot(string $root): void
    {
        if (is_dir($root)) {
            return;
        }
        if (! @mkdir($root, 0o755, true) && ! is_dir($root)) {
            throw new RuntimeException("Failed to create worktree root '{$root}'.");
        }
    }

    /**
     * Branch names allow `/` (e.g. `feat/foo`) but we want every worktree
     * to live as a single directory entry under the root, so flatten any
     * separators to dashes.
     */
    private function sanitiseBranch(string $branch): string
    {
        $clean = preg_replace('#[/\\\\]+#', '-', $branch) ?? $branch;

        return trim($clean, '-');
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

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = @scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path.DIRECTORY_SEPARATOR.$item;
            if (is_dir($full) && ! is_link($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }
}

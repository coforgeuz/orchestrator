<?php

declare(strict_types=1);

namespace App\GitHub;

use App\GitHub\Contracts\CommandRunner;
use App\Models\Project;
use App\Models\Run;
use App\Support\AiTeamLog;
use Throwable;

/**
 * Lazy garbage collector for worktrees whose PR has been merged.
 *
 * We don't poll. Instead, every time a new Run is starting for a project
 * we sweep prior Runs in that project: if the PR for a retained worktree
 * is now merged, the worktree is removed. Closed-without-merge PRs are
 * left alone (operator may still want the local checkout).
 */
final class MergedWorktreeCleaner
{
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly WorktreeManager $worktrees,
    ) {}

    public function sweep(Project $project): void
    {
        $candidates = Run::query()
            ->where('project_id', $project->id)
            ->whereNotNull('pr_url')
            ->whereNotNull('working_dir')
            ->get();

        foreach ($candidates as $run) {
            $path = (string) $run->working_dir;
            if ($path === '' || ! is_dir($path)) {
                continue;
            }

            try {
                if (! $this->isMerged((string) $run->pr_url, $path)) {
                    continue;
                }

                $this->worktrees->remove($path);

                AiTeamLog::info('[ai-team] merged worktree removed', [
                    'action' => 'worktree.merged.removed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'pr_url' => $run->pr_url,
                    'path' => $path,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning('[ai-team] merged worktree sweep failed', [
                    'action' => 'worktree.merged.sweep.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'pr_url' => $run->pr_url,
                    'path' => $path,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Ask `gh` whether this PR is merged. Best-effort: any non-zero exit
     * (auth missing, network blip, gh not installed) is treated as
     * "don't know — leave the worktree alone".
     */
    private function isMerged(string $prUrl, string $cwd): bool
    {
        $result = $this->runner->run(
            ['gh', 'pr', 'view', $prUrl, '--json', 'merged', '-q', '.merged'],
            $cwd,
        );

        if ($result['exitCode'] !== 0) {
            return false;
        }

        return trim($result['stdout']) === 'true';
    }
}

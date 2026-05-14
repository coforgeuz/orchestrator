<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\Agents\Role;
use App\GitHub\GitHubService;
use App\GitHub\WorktreeManager;
use App\Models\AgentMessage;
use App\Models\ProjectPath;
use App\Models\Run;
use App\Models\TaskRun;
use App\Support\AiTeamLog;
use App\Support\Settings;
use App\Tasks\Contracts\TrackerRegistry;
use App\Telegram\TelegramNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class FinalizeRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $runId) {}

    public function handle(
        TrackerRegistry $trackers,
        GitHubService $git,
        WorktreeManager $worktrees,
        TelegramNotifier $notifier,
    ): void {
        /** @var Run|null $run */
        $run = Run::with('tasks')->find($this->runId);

        if ($run === null || $run->status === Run::STATUS_COMPLETED) {
            AiTeamLog::debug('[ai-team] finaliser skip (missing or already completed)', [
                'run_id' => $this->runId,
                'status' => $run?->status,
            ]);

            return;
        }

        $project = $run->project;
        if ($project === null) {
            AiTeamLog::warning('[ai-team] finaliser cannot resolve project, aborting', [
                'run_id' => $run->id,
            ]);

            return;
        }

        $tracker = $trackers->for($project);

        AiTeamLog::info('[ai-team] finaliser begin', [
            'action' => 'run.finalising',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'project' => $project->name,
        ]);

        $summary = $this->summarise($run);
        $reviewStatus = Settings::string('status_review', 'Review');

        $workingDirs = $this->distinctWorkingDirs($run);
        /** @var array<string,string> $prUrls */
        $prUrls = [];

        if ($workingDirs === []) {
            // PM-only / delegation runs may have no cwd — nothing on disk
            // to ship, so skip the PR step entirely.
            AiTeamLog::info("[ai-team] no working dir on run {$run->issue_key} — skipping PR open", [
                'action' => 'pr.skipped',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'reason' => 'no_working_dir',
            ]);
        } else {
            $projectPaths = $project->paths()->get();

            foreach ($workingDirs as $workingDir) {
                $matchedPath = $this->matchProjectPath($workingDir, $projectPaths);
                $baseBranch = $matchedPath?->base_branch;

                try {
                    $url = $git->openPullRequest(
                        workingDir: $workingDir,
                        issueKey: $run->issue_key,
                        title: "{$run->issue_key}: ".$this->primaryTitle($run),
                        body: $summary,
                        baseBranch: $baseBranch !== null && $baseBranch !== '' ? $baseBranch : null,
                    );
                    if ($url !== null) {
                        $prUrls[$workingDir] = $url;
                        AiTeamLog::info("[ai-team] pull request opened for {$run->issue_key}", [
                            'action' => 'pr.opened',
                            'run_id' => $run->id,
                            'issue_key' => $run->issue_key,
                            'role' => Role::ProjectManager->value,
                            'working_dir' => $workingDir,
                            'pr_url' => $url,
                        ]);
                    } else {
                        AiTeamLog::info("[ai-team] no changes to open PR for {$run->issue_key}", [
                            'action' => 'pr.skipped',
                            'run_id' => $run->id,
                            'issue_key' => $run->issue_key,
                            'working_dir' => $workingDir,
                        ]);
                    }
                } catch (Throwable $e) {
                    AiTeamLog::warning("[ai-team] failed to open PR for {$run->issue_key}: {$e->getMessage()}", [
                        'action' => 'pr.failed',
                        'run_id' => $run->id,
                        'issue_key' => $run->issue_key,
                        'working_dir' => $workingDir,
                        'exception' => $e::class,
                    ]);
                }
            }
        }

        $prUrl = $prUrls === [] ? null : reset($prUrls);

        if ($prUrls !== []) {
            $body = count($prUrls) === 1
                ? 'PR opened: '.reset($prUrls)
                : "PRs opened:\n".implode("\n", array_map(
                    static fn (string $url): string => "- {$url}",
                    array_values($prUrls),
                ));

            try {
                $tracker->addComment($run->issue_key, $body, Role::ProjectManager);
                AiTeamLog::info("[ai-team] PR URLs posted to {$run->issue_key}", [
                    'action' => 'comment.posted',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'role' => Role::ProjectManager->value,
                    'preview' => mb_substr($body, 0, 200),
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] failed to post PR URLs to {$run->issue_key}: {$e->getMessage()}", [
                    'action' => 'comment.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'role' => Role::ProjectManager->value,
                    'exception' => $e::class,
                ]);
            }
        }

        try {
            $tracker->transition($run->issue_key, $reviewStatus);
            AiTeamLog::info("[ai-team] task transitioned to {$reviewStatus}", [
                'action' => 'task.transitioned',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'to_status' => $reviewStatus,
            ]);
            try {
                $tracker->addComment(
                    $run->issue_key,
                    "ai-team finished the run and moved this task to {$reviewStatus}.",
                    Role::ProjectManager,
                );
                AiTeamLog::info("[ai-team] review comment posted on {$run->issue_key}", [
                    'action' => 'comment.posted',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'role' => Role::ProjectManager->value,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] failed to post {$reviewStatus} comment on {$run->issue_key}: {$e->getMessage()}", [
                    'action' => 'comment.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'role' => Role::ProjectManager->value,
                    'exception' => $e::class,
                ]);
            }
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to transition {$run->issue_key} to {$reviewStatus}: {$e->getMessage()}", [
                'action' => 'task.transition.failed',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'to_status' => $reviewStatus,
                'exception' => $e::class,
            ]);
        }

        $this->stripAgentLabels($run, $tracker);

        try {
            $tracker->unassign($run->issue_key);
            AiTeamLog::info("[ai-team] ticket {$run->issue_key} unassigned", [
                'action' => 'task.unassigned',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
            ]);
            try {
                $tracker->addComment($run->issue_key, 'ai-team cleared the assignee.', Role::ProjectManager);
                AiTeamLog::info("[ai-team] unassign comment posted on {$run->issue_key}", [
                    'action' => 'comment.posted',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'role' => Role::ProjectManager->value,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] failed to post unassign comment on {$run->issue_key}: {$e->getMessage()}", [
                    'action' => 'comment.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'role' => Role::ProjectManager->value,
                    'exception' => $e::class,
                ]);
            }
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to unassign {$run->issue_key}: {$e->getMessage()}", [
                'action' => 'task.unassign.failed',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'exception' => $e::class,
            ]);
        }

        $run->update([
            'status' => Run::STATUS_COMPLETED,
            'summary' => $summary,
            'pr_url' => $prUrl,
            'pr_urls' => $prUrls === [] ? null : $prUrls,
        ]);

        AgentMessage::create([
            'run_id' => $run->id,
            'author' => 'system',
            'body' => 'Run finalised. '.($prUrls === []
                ? 'PR: none'
                : 'PR(s): '.implode(', ', array_values($prUrls))),
        ]);

        AiTeamLog::info('[ai-team] run completed', [
            'action' => 'run.completed',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'pr_url' => $prUrl,
            'pr_urls' => $prUrls,
        ]);

        $firstFailedTask = $run->tasks
            ->first(static fn (TaskRun $t): bool => $t->status === TaskRun::STATUS_FAILED);

        if ($firstFailedTask !== null) {
            $notifier->notifyRunFailed($run, $firstFailedTask, (string) $firstFailedTask->output, $prUrls);
        } else {
            $notifier->notifyRunCompleted($run, $prUrls);
        }

        $this->cleanupWorktrees($run, $worktrees, $workingDirs, $prUrls);
    }

    /**
     * Distinct cwds touched by this run: every TaskRun's recorded
     * working_dir, plus Run.working_dir as a fallback bucket. Preserves
     * the order TaskRuns appeared in so single-repo runs keep their
     * historical PR-target stability.
     *
     * @return list<string>
     */
    private function distinctWorkingDirs(Run $run): array
    {
        $seen = [];
        $out = [];

        foreach ($run->tasks as $taskRun) {
            $dir = (string) $taskRun->working_dir;
            if ($dir === '' || isset($seen[$dir])) {
                continue;
            }
            $seen[$dir] = true;
            $out[] = $dir;
        }

        $runDir = (string) $run->working_dir;
        if ($runDir !== '' && ! isset($seen[$runDir])) {
            $out[] = $runDir;
        }

        return $out;
    }

    /**
     * Tear down the per-Run worktrees on a successful finalisation. Each
     * distinct path the run touched is decided independently:
     *
     *  - PR was opened from this path → retain on disk until that PR is
     *    merged (MergedWorktreeCleaner sweeps later).
     *  - Any task failed → retain every worktree so operators can inspect
     *    what's left across all repos the run touched.
     *  - Otherwise (no PR for this path, no failures) → remove now.
     *
     * Only cleans up paths that look like worktrees we created (under
     * `<repo>/.team/worktrees/<branch>`). A Run still on the canonical
     * project path is left alone.
     *
     * @param  list<string>  $workingDirs
     * @param  array<string,string>  $prUrls
     */
    private function cleanupWorktrees(Run $run, WorktreeManager $worktrees, array $workingDirs, array $prUrls): void
    {
        if ($workingDirs === []) {
            return;
        }

        $hadFailure = $run->tasks()
            ->where('status', TaskRun::STATUS_FAILED)
            ->exists();

        foreach ($workingDirs as $path) {
            if (! $this->isWorktreePath($path)) {
                continue;
            }

            if (isset($prUrls[$path])) {
                AiTeamLog::info('[ai-team] worktree retained until PR is merged', [
                    'action' => 'worktree.retained',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'path' => $path,
                    'reason' => 'pr_open',
                ]);

                continue;
            }

            if ($hadFailure) {
                AiTeamLog::info('[ai-team] worktree retained for debugging (run had failures)', [
                    'action' => 'worktree.retained',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'path' => $path,
                    'reason' => 'task_failure',
                ]);

                continue;
            }

            try {
                $worktrees->remove($path);
                AiTeamLog::info('[ai-team] worktree removed', [
                    'action' => 'worktree.removed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'path' => $path,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning('[ai-team] worktree remove failed', [
                    'action' => 'worktree.remove.failed',
                    'run_id' => $run->id,
                    'issue_key' => $run->issue_key,
                    'path' => $path,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Find the ProjectPath row whose `path` is the longest prefix of the
     * given working directory. Worktrees live at
     * `<canonical>/.team/worktrees/<branch>`, so the canonical project path
     * is a prefix and longest-match unambiguously picks the owning row
     * even when one project has nested paths.
     *
     * @param  iterable<int, ProjectPath>  $projectPaths
     */
    private function matchProjectPath(string $workingDir, iterable $projectPaths): ?ProjectPath
    {
        $normalisedWorkingDir = $this->normalisePath($workingDir);

        $best = null;
        $bestLen = -1;

        foreach ($projectPaths as $candidate) {
            $candidatePath = $this->normalisePath((string) $candidate->path);
            if ($candidatePath === '') {
                continue;
            }
            $prefix = rtrim($candidatePath, '/').'/';
            if ($normalisedWorkingDir === $candidatePath || str_starts_with($normalisedWorkingDir, $prefix)) {
                $len = strlen($candidatePath);
                if ($len > $bestLen) {
                    $best = $candidate;
                    $bestLen = $len;
                }
            }
        }

        return $best;
    }

    private function normalisePath(string $path): string
    {
        $normalised = str_replace('\\', '/', $path);

        return rtrim($normalised, '/');
    }

    private function isWorktreePath(string $path): bool
    {
        $normalised = str_replace('\\', '/', $path);
        $needle = '/'.WorktreeManager::ROOT_DIR_NAME.'/';

        return str_contains($normalised, $needle);
    }

    /**
     * Drop the agent-routing labels we recognise on this project so a
     * Review-status ticket doesn't keep matching the JQL on the next
     * poll. Only labels configured on a project agent are removed —
     * any human/business labels stay untouched.
     */
    private function stripAgentLabels(Run $run, $tracker): void
    {
        $project = $run->project;
        if ($project === null) {
            return;
        }

        $labels = [];
        foreach ($project->agents()->get()->unique('id') as $agent) {
            foreach ((array) ($agent->labels ?? []) as $lbl) {
                if (is_string($lbl) && trim($lbl) !== '') {
                    $labels[] = trim($lbl);
                }
            }
        }
        $labels = array_values(array_unique($labels));

        if ($labels === []) {
            return;
        }

        try {
            $tracker->removeLabels($run->issue_key, $labels);
            AiTeamLog::info('[ai-team] agent labels stripped on review', [
                'action' => 'task.labels.stripped',
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'labels' => $labels,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to strip labels on {$run->issue_key}: {$e->getMessage()}", [
                'run_id' => $run->id,
                'issue_key' => $run->issue_key,
                'exception' => $e::class,
            ]);
        }
    }

    private function primaryTitle(Run $run): string
    {
        return (string) ($run->tasks->first()?->title ?? 'changes');
    }

    private function summarise(Run $run): string
    {
        $sections = $run->tasks
            ->sortBy('finished_at')
            ->map(static fn (TaskRun $t): string => sprintf(
                "## %s (%s) — %s\nstatus: %s\n\n%s",
                $t->task_id,
                $t->role,
                $t->title,
                $t->status,
                trim((string) $t->output),
            ));

        return "Run summary for {$run->issue_key}\n\n".$sections->implode("\n\n---\n\n");
    }
}

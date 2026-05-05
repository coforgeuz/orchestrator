<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\GitHub\GitHubService;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Support\AiTeamLog;
use App\Tasks\Contracts\TrackerRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Aggregates the run's outputs, opens a GitHub PR, posts the PR URL on
 * Jira, and transitions the issue to Review. Idempotent: if the run is
 * already finalised, exits cleanly so duplicate dispatches are harmless.
 */
final class FinalizeRun implements ShouldQueue
{
    use Dispatchable, Queueable, InteractsWithQueue, SerializesModels;

    public function __construct(public readonly int $runId) {}

    public function handle(TrackerRegistry $trackers, GitHubService $git): void
    {
        /** @var Run|null $run */
        $run = Run::with('tasks')->find($this->runId);

        if ($run === null || $run->status === Run::STATUS_COMPLETED) {
            AiTeamLog::debug('[ai-team] finaliser skip (missing or already completed)', [
                'run_id' => $this->runId,
                'status' => $run?->status,
            ]);
            return;
        }

        $trackerName = (string) data_get($run->issue_payload, 'tracker', 'jira');
        $tracker = $trackers->get($trackerName);

        AiTeamLog::info('[ai-team] finaliser begin', [
            'run_id'    => $run->id,
            'issue_key' => $run->issue_key,
            'tracker'   => $trackerName,
            'tasks'     => $run->tasks->map(static fn (TaskRun $t): array => [
                'task_id' => $t->task_id,
                'role'    => $t->role,
                'status'  => $t->status,
            ])->all(),
        ]);

        $summary = $this->summarise($run);
        $reviewStatus = (string) config('trackers.statuses.review', 'Review');

        try {
            $tracker->addComment($run->issue_key, $summary);
            AiTeamLog::info('[ai-team] finaliser posted summary comment', [
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to post summary on {$run->issue_key}: {$e->getMessage()}", [
                'run_id'    => $run->id,
                'exception' => $e::class,
            ]);
        }

        $prUrl = null;
        try {
            $prUrl = $git->openPullRequest(
                workingDir: $run->working_dir,
                issueKey: $run->issue_key,
                title: "{$run->issue_key}: " . $this->primaryTitle($run),
                body: $summary,
            );
            AiTeamLog::info('[ai-team] finaliser opened PR', [
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
                'pr_url'    => $prUrl,
            ]);
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to open PR for {$run->issue_key}: {$e->getMessage()}", [
                'run_id'    => $run->id,
                'exception' => $e::class,
            ]);
        }

        if ($prUrl !== null) {
            try {
                $tracker->addComment($run->issue_key, "PR opened: {$prUrl}");
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] failed to post PR URL to {$run->issue_key}: {$e->getMessage()}", [
                    'run_id'    => $run->id,
                    'exception' => $e::class,
                ]);
            }
        }

        try {
            $tracker->transition($run->issue_key, $reviewStatus);
            AiTeamLog::info('[ai-team] finaliser transitioned issue', [
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
                'to_status' => $reviewStatus,
            ]);

            try {
                $tracker->addComment(
                    $run->issue_key,
                    "ai-team finished the run and moved this task to {$reviewStatus}."
                );
                AiTeamLog::info('[ai-team] transition comment posted', [
                    'run_id'    => $run->id,
                    'issue_key' => $run->issue_key,
                    'to_status' => $reviewStatus,
                ]);
            } catch (Throwable $e) {
                AiTeamLog::warning(
                    "[ai-team] failed to post {$reviewStatus} comment on {$run->issue_key}: {$e->getMessage()}",
                    ['run_id' => $run->id, 'exception' => $e::class]
                );
            }
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to transition {$run->issue_key} to {$reviewStatus}: {$e->getMessage()}", [
                'run_id'    => $run->id,
                'exception' => $e::class,
            ]);
        }

        try {
            $tracker->unassign($run->issue_key);
            AiTeamLog::info('[ai-team] finaliser unassigned issue', [
                'run_id'    => $run->id,
                'issue_key' => $run->issue_key,
            ]);

            try {
                $tracker->addComment($run->issue_key, 'ai-team cleared the assignee.');
            } catch (Throwable $e) {
                AiTeamLog::warning(
                    "[ai-team] failed to post unassign comment on {$run->issue_key}: {$e->getMessage()}",
                    ['run_id' => $run->id, 'exception' => $e::class]
                );
            }
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to unassign {$run->issue_key}: {$e->getMessage()}", [
                'run_id'    => $run->id,
                'exception' => $e::class,
            ]);
        }

        $run->update([
            'status'  => Run::STATUS_COMPLETED,
            'summary' => $summary,
            'pr_url'  => $prUrl,
        ]);

        AgentMessage::create([
            'run_id' => $run->id,
            'author' => 'system',
            'body'   => "Run finalised. PR: " . ($prUrl ?? 'none'),
        ]);

        AiTeamLog::info('[ai-team] run finalised', [
            'run_id'    => $run->id,
            'issue_key' => $run->issue_key,
            'pr_url'    => $prUrl,
        ]);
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

        return "Run summary for {$run->issue_key}\n\n" . $sections->implode("\n\n---\n\n");
    }
}

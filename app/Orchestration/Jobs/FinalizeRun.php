<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\GitHub\GitHubService;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Tasks\Contracts\TrackerRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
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
            return;
        }

        $trackerName = (string) data_get($run->issue_payload, 'tracker', 'jira');
        $tracker = $trackers->get($trackerName);

        $summary = $this->summarise($run);
        $reviewStatus = (string) config('trackers.statuses.review', 'Review');

        try {
            $tracker->addComment($run->issue_key, $summary);
        } catch (Throwable $e) {
            Log::warning("Failed to post summary on {$run->issue_key}: {$e->getMessage()}");
        }

        $prUrl = null;
        try {
            $prUrl = $git->openPullRequest(
                workingDir: $run->working_dir,
                issueKey: $run->issue_key,
                title: "{$run->issue_key}: " . $this->primaryTitle($run),
                body: $summary,
            );
        } catch (Throwable $e) {
            Log::warning("Failed to open PR for {$run->issue_key}: {$e->getMessage()}");
        }

        if ($prUrl !== null) {
            try {
                $tracker->addComment($run->issue_key, "PR opened: {$prUrl}");
            } catch (Throwable $e) {
                Log::warning("Failed to post PR URL to {$run->issue_key}: {$e->getMessage()}");
            }
        }

        try {
            $tracker->transition($run->issue_key, $reviewStatus);
        } catch (Throwable $e) {
            Log::warning("Failed to transition {$run->issue_key} to {$reviewStatus}: {$e->getMessage()}");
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

<?php

declare(strict_types=1);

namespace App\Orchestration\Jobs;

use App\Agents\Role;
use App\GitHub\GitHubService;
use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Support\AiTeamLog;
use App\Support\Settings;
use App\Tasks\Contracts\TrackerRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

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

        $project = $run->project;
        if ($project === null) {
            AiTeamLog::warning('[ai-team] finaliser cannot resolve project, aborting', [
                'run_id' => $run->id,
            ]);
            return;
        }

        $tracker = $trackers->for($project);

        AiTeamLog::info('[ai-team] finaliser begin', [
            'run_id'    => $run->id,
            'issue_key' => $run->issue_key,
            'project'   => $project->name,
        ]);

        $summary = $this->summarise($run);
        $reviewStatus = Settings::string('status_review', 'Review');

        $prUrl = null;
        try {
            $prUrl = $git->openPullRequest(
                workingDir: $run->working_dir,
                issueKey: $run->issue_key,
                title: "{$run->issue_key}: " . $this->primaryTitle($run),
                body: $summary,
            );
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to open PR for {$run->issue_key}: {$e->getMessage()}", [
                'run_id' => $run->id, 'exception' => $e::class,
            ]);
        }

        if ($prUrl !== null) {
            try {
                $tracker->addComment($run->issue_key, "PR opened: {$prUrl}", Role::ProjectManager);
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] failed to post PR URL to {$run->issue_key}: {$e->getMessage()}", [
                    'run_id' => $run->id, 'exception' => $e::class,
                ]);
            }
        }

        try {
            $tracker->transition($run->issue_key, $reviewStatus);
            try {
                $tracker->addComment(
                    $run->issue_key,
                    "ai-team finished the run and moved this task to {$reviewStatus}.",
                    Role::ProjectManager,
                );
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] failed to post {$reviewStatus} comment on {$run->issue_key}: {$e->getMessage()}", [
                    'run_id' => $run->id, 'exception' => $e::class,
                ]);
            }
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to transition {$run->issue_key} to {$reviewStatus}: {$e->getMessage()}", [
                'run_id' => $run->id, 'exception' => $e::class,
            ]);
        }

        try {
            $tracker->unassign($run->issue_key);
            try {
                $tracker->addComment($run->issue_key, 'ai-team cleared the assignee.', Role::ProjectManager);
            } catch (Throwable $e) {
                AiTeamLog::warning("[ai-team] failed to post unassign comment on {$run->issue_key}: {$e->getMessage()}", [
                    'run_id' => $run->id, 'exception' => $e::class,
                ]);
            }
        } catch (Throwable $e) {
            AiTeamLog::warning("[ai-team] failed to unassign {$run->issue_key}: {$e->getMessage()}", [
                'run_id' => $run->id, 'exception' => $e::class,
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

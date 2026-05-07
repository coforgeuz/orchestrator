<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Models\AgentMessage;
use App\Models\Run;
use App\Models\TaskRun;
use App\Tasks\TaskComment;
use App\Tasks\TaskItem;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Throwable;

/**
 * Single source of truth for the prompt each agent sees. Keeping this
 * out of the agents and the orchestrator gives us one place to evolve
 * prompt shape and one obvious place to test it.
 */
final class PromptComposer
{
    /**
     * Task payload the PM sees. Returned-vs-new framing comes from the
     * caller checking SeenIssue state before the run starts.
     *
     * When `$sinceComments` is set (returned tasks), only comments newer
     * than that cutoff are shown — reviewer feedback added since the last
     * run is what the PM should react to. Older comments stay on the
     * TaskItem (and are persisted on the run's issue_payload) for audit.
     */
    /**
     * @param  list<string>  $availableRoles  Worker role values (e.g. ['backend','qa']) that
     *                                        actually have an enabled agent on this project. The PM
     *                                        is forbidden by the framework protocol from emitting
     *                                        subtasks for any other role — the orchestrator can't
     *                                        resolve an agent for them, and the run would fail.
     */
    public function forProjectManager(
        TaskItem $item,
        bool $returned,
        ?CarbonInterface $sinceComments = null,
        array $availableRoles = [],
    ): string {
        $intro = $returned
            ? "This {$item->tracker} task was previously worked on and has been RETURNED to the open queue. "
              . 'Reviewer feedback added since the last run is in the comments below — read them and address what is requested.'
            : "You are picking up a {$item->tracker} task that just entered the open queue.";

        $filtered = $this->commentsSince($item->comments, $sinceComments);

        $cutoffNote = $sinceComments !== null
            ? sprintf(' (showing %d of %d, newer than %s)', count($filtered), count($item->comments), $sinceComments->toIso8601String())
            : '';

        $comments = $filtered === []
            ? '(no new comments)'
            : implode("\n", array_map(
                static fn (TaskComment $c): string => "- [{$c->createdAt}] {$c->author}: {$c->body}",
                $filtered,
            ));

        $rolesList = $availableRoles === []
            ? '(none — refuse to plan; emit needs_clarification)'
            : implode(', ', $availableRoles);

        return <<<PROMPT
            {$intro}

            Available roles on this project (you may ONLY emit subtasks for these): {$rolesList}

            Tracker: {$item->tracker}
            ID: {$item->id}
            Type: {$item->type}
            Priority: {$item->priority}
            Assignee: {$item->assignee}
            Title: {$item->title}

            Description:
            {$item->description}

            Comments (oldest first — reviewer feedback lives here){$cutoffNote}:
            {$comments}
            PROMPT;
    }

    /**
     * @param  list<TaskComment>  $comments
     * @return list<TaskComment>
     */
    private function commentsSince(array $comments, ?CarbonInterface $cutoff): array
    {
        if ($cutoff === null) {
            return $comments;
        }

        $cutoffTs = $cutoff->getTimestamp();

        return array_values(array_filter(
            $comments,
            static function (TaskComment $c) use ($cutoffTs): bool {
                if ($c->createdAt === '') {
                    // Unknown timestamp → include it; better to over-report
                    // than to miss reviewer feedback.
                    return true;
                }
                try {
                    return (new DateTimeImmutable($c->createdAt))->getTimestamp() > $cutoffTs;
                } catch (Throwable) {
                    return true;
                }
            },
        ));
    }

    /**
     * Worker prompt for backend/frontend/qa. Includes the task context,
     * the worker's specific subtask, and any output from upstream task_runs
     * the worker depends on so the discussion is real.
     *
     * `$workingDir` is the cwd actually handed to this worker's CLI — pass
     * it explicitly rather than reading $run->working_dir, because each
     * worker may operate on a different path within the project.
     */
    public function forWorker(TaskItem $item, Run $run, TaskRun $task, ?string $workingDir = null): string
    {
        $teamStatus = $this->teamStatus($run, $task);
        $upstream = $this->upstreamSummary($run, $task);
        $commentsBlock = $this->workerCommentsBlock($item, $task);
        $delegationBlock = $this->delegationBlock($run, $task);
        $parseFeedback = $this->parseRetryFeedback($task);
        $teamRules = $this->teamCollaborationRules();

        $description = trim($item->description) !== '' ? $item->description : '(no description)';
        $effectiveDir = $workingDir ?? $run->working_dir;
        $workingDirLine = (string) $effectiveDir !== ''
            ? "Working directory: {$effectiveDir}"
            : 'Working directory: (none — agent has no path; do not write files)';

        return <<<PROMPT
            Task: {$item->id} — {$item->title}
            {$workingDirLine}
            {$parseFeedback}
            Team status (so you know where you sit in the run):
            {$teamStatus}

            Your subtask ({$task->task_id}, role={$task->role}):
            Title: {$task->title}
            Description:
            {$task->description}

            Upstream agent output you can rely on:
            {$upstream}
            {$delegationBlock}
            Original task description (read this — it is the source of truth from the reporter):
            {$description}
            {$commentsBlock}

            {$teamRules}
            PROMPT;
    }

    /**
     * If this TaskRun was bounced back because its previous output failed to
     * parse, surface the parser's feedback up front so the agent can correct
     * its format. Reads the latest [parse_feedback] system message attached
     * to this task; bare text on first run.
     */
    private function parseRetryFeedback(TaskRun $task): string
    {
        if ((int) ($task->parse_retries ?? 0) === 0) {
            return '';
        }

        $latest = AgentMessage::where('task_run_id', $task->id)
            ->where('author', 'system')
            ->where('body', 'like', '[parse_feedback]%')
            ->orderByDesc('id')
            ->first();

        $body = $latest !== null
            ? trim(preg_replace('/^\[parse_feedback\]\s*/', '', (string) $latest->body) ?? '')
            : 'Previous output was rejected by the parser.';

        return "\n\n!! YOUR PREVIOUS RESPONSE WAS REJECTED (attempt {$task->parse_retries}) !!\n{$body}\n";
    }

    /**
     * Cross-cutting team rules every worker sees. These are NOT per-role
     * skills — they describe how the agents on a single run coordinate, and
     * map to two extra JSON actions the orchestrator interprets:
     *  - needs_delegation → another role's input is required and that role
     *    isn't on this run; orchestrator routes the request and pauses you
     *  - needs_wait → another role IS on this run and currently producing
     *    output you depend on; orchestrator pauses you until they finish
     *
     * Decide which one applies by reading the team status block above.
     */
    private function teamCollaborationRules(): string
    {
        return <<<RULES
            Team collaboration rules (apply to every run, every role):

            You are not working alone. Other agents on this run are listed in
            the team status block. Before you make assumptions, check it.

            1. Need input from another role that IS NOT on this run?
               Don't guess. Don't invent a contract. Delegate.
               Reply with:
                 {"action":"needs_delegation","target_role":"<role>","question":"<what you need>"}
               Examples:
                 - You're backend writing an API and there's no frontend on the run →
                   ask frontend what shape they need (fields, status codes, pagination).
                 - You're qa and the task description is implementation-light →
                   ask backend/frontend for the test plan they expect you to verify.

            2. Need output from another role that IS on this run, and their
               status is "running" or "pending"?
               Don't ask the human, don't assume defaults, don't proceed on
               half-information. Pause and wait.
               Reply with:
                 {"action":"needs_wait","wait_on_task_id":"<their task_id from team status>","reason":"<one line>"}
               You will be re-run automatically when they finish; their output
               will be visible in upstream / team status next time.
               Examples:
                 - You're frontend wiring up real backend APIs while backend's
                   subtask is still running → wait, don't mock.
                 - You're qa and the implementer's subtask isn't completed yet →
                   wait, there's nothing to test.
                 - You're security and the build artifact isn't ready → wait.

            3. Need output from a role that IS on this run and already completed?
               Their result is already in the upstream / delegation block above.
               Read it. Don't re-ask, don't re-delegate.

            4. Blocked by something only the human reporter can answer
               (ambiguous requirements, missing access, business decision)?
               That's the existing clarification flow:
                 {"action":"needs_clarification","question":"<...>"}

            Pick exactly one of: complete | needs_clarification | needs_delegation | needs_wait.
            RULES;
    }

    /**
     * If this TaskRun delegated to another agent (and that delegate has
     * since produced output) OR is itself a delegate of an earlier
     * TaskRun, expose the relevant chain so both sides have full context
     * when they run.
     */
    private function delegationBlock(Run $run, TaskRun $task): string
    {
        $sections = [];

        // Case A: this TaskRun is a delegate — show the delegator's
        // request and any prior context the delegator built up.
        if ($task->delegated_from_task_run_id !== null) {
            $delegator = TaskRun::find($task->delegated_from_task_run_id);
            if ($delegator !== null) {
                $request = trim((string) $delegator->delegation_question);
                $sections[] = "You were delegated this work by {$delegator->role}. Their request:\n{$request}";
                if (trim((string) $delegator->output) !== '') {
                    $sections[] = "{$delegator->role}'s prior partial output:\n" . trim((string) $delegator->output);
                }
            }
        }

        // Case B: this TaskRun previously delegated to others; surface every
        // delegate's completed output so the resuming agent sees their answers.
        $delegates = TaskRun::where('run_id', $run->id)
            ->where('delegated_from_task_run_id', $task->id)
            ->where('status', TaskRun::STATUS_COMPLETED)
            ->orderBy('finished_at')
            ->get();

        foreach ($delegates as $d) {
            $sections[] = "Delegate {$d->role} responded:\n" . trim((string) $d->output);
        }

        if ($sections === []) return '';

        return "\n\nDelegation chain:\n" . implode("\n\n", $sections) . "\n";
    }

    /**
     * One-line-per-sibling status block, e.g.
     *   - be-1 (backend): completed
     *   - fe-1 (frontend): running
     *   - qa-1 (qa): pending  ← you are here
     * Cheap situational awareness without dumping sibling outputs into
     * the prompt — full outputs only flow in via depends_on.
     */
    private function teamStatus(Run $run, TaskRun $current): string
    {
        $siblings = $run->tasks()
            ->orderBy('id')
            ->get();

        if ($siblings->isEmpty()) {
            return '(no other subtasks in this run)';
        }

        return $siblings
            ->map(static function (TaskRun $t) use ($current): string {
                $marker = $t->id === $current->id ? '  ← you are here' : '';
                return "- {$t->task_id} ({$t->role}): {$t->status}{$marker}";
            })
            ->implode("\n");
    }

    /**
     * Surface every comment on the ticket to the worker, with replies added
     * since the worker last started flagged separately. Workers in the
     * single-role flow have no PM digesting comments for them, so they need
     * the full thread; in the PM flow it is still cheap insurance against
     * something the PM did not capture in the subtask description.
     */
    private function workerCommentsBlock(TaskItem $item, TaskRun $task): string
    {
        if ($item->comments === []) {
            return "\n\nComments on this task (oldest first — read these, reviewer/reporter feedback lives here):\n(no comments)";
        }

        $cutoffTs = $task->started_at?->getTimestamp();

        $rendered = implode("\n", array_map(
            static fn (TaskComment $c): string => "- [{$c->createdAt}] {$c->author}: {$c->body}",
            $item->comments,
        ));

        $block = "\n\nComments on this task (oldest first — read these, reviewer/reporter feedback lives here):\n{$rendered}";

        if ($cutoffTs === null) {
            return $block;
        }

        $sinceResume = array_values(array_filter(
            $item->comments,
            static function (TaskComment $c) use ($cutoffTs): bool {
                if ($c->createdAt === '') {
                    return false;
                }
                try {
                    return (new DateTimeImmutable($c->createdAt))->getTimestamp() > $cutoffTs;
                } catch (Throwable) {
                    return false;
                }
            },
        ));

        if ($sinceResume === []) {
            return $block;
        }

        $resumeRendered = implode("\n", array_map(
            static fn (TaskComment $c): string => "- [{$c->createdAt}] {$c->author}: {$c->body}",
            $sinceResume,
        ));

        return $block
            . "\n\nReplies added since you last paused (these answer your clarification or update the request):\n{$resumeRendered}";
    }

    private function upstreamSummary(Run $run, TaskRun $task): string
    {
        $deps = $task->depends_on ?? [];
        if ($deps === []) {
            return '(no upstream dependencies)';
        }

        $upstream = $run->tasks()
            ->whereIn('task_id', $deps)
            ->orderBy('finished_at')
            ->get();

        if ($upstream->isEmpty()) {
            return '(upstream tasks have not produced output yet)';
        }

        return $upstream
            ->map(fn (TaskRun $u): string => "## {$u->task_id} ({$u->role}) — {$u->title}\n" . trim((string) $u->output))
            ->implode("\n\n");
    }
}

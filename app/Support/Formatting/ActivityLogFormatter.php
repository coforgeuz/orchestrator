<?php

declare(strict_types=1);

namespace App\Support\Formatting;

/**
 * Turns an internal action code + context into a first-person, plain-
 * language sentence for the activity-log feed. Every action has a
 * short list of variants and the formatter picks one deterministically
 * from a seed (typically the log row id), so the same row always
 * renders the same wording but consecutive rows for the same action
 * sound different rather than robotic.
 *
 * No LLM call. No "[ai-team]" prefix. No "System update:" preamble —
 * the row already shows the agent badge separately, so the sentence
 * itself stays purely first-person.
 */
final class ActivityLogFormatter
{
    /**
     * @param  array<string,mixed>  $context
     */
    public static function format(
        ?string $action,
        array $context = [],
        ?string $previousAction = null,
        ?int $seed = null,
    ): string {
        $action = is_string($action) ? trim($action) : '';
        $role = self::stringOrNull($context['role'] ?? null);
        $seed = max(0, (int) ($seed ?? 0));

        $variants = self::variantsFor($action, $context, $previousAction, $role);

        if ($variants === []) {
            return self::fallback($action, $role);
        }

        return $variants[$seed % count($variants)];
    }

    /**
     * @param  array<string,mixed>  $context
     * @return list<string>
     */
    private static function variantsFor(string $action, array $context, ?string $previousAction, ?string $role): array
    {
        return match ($action) {
            'task.pickup' => [
                "A fresh task just landed — I'm getting the team together to take it on.",
                'Just picked up a new task. Lining up who does what now.',
                "New task in. I'm reading it through and kicking things off.",
                "A new request came in — I'm pulling the team in to start on it.",
            ],
            'task.transitioned' => self::taskTransitioned($context),
            'task.assigned' => self::taskAssigned($context),
            'pm.planning' => self::pmPlanning($previousAction),
            'pm.plan_produced' => [
                "I've broken the work down and lined up the team's pieces.",
                "Plan's ready — I've split this up across the team.",
                "I'm done planning. Each teammate has their piece queued up.",
            ],
            'comment.posted' => self::commentPosted($role),
            'comment.failed' => [
                "I tried to leave a note but it didn't go through. I'll try again.",
                "My update didn't post — I'll give it another try.",
            ],
            'jira_assign_falling_back_to_service_accountid' => [
                "I couldn't assign this to a specific teammate, so I'm putting it on our shared team account for now.",
                "No individual account matched, so I've left this on the shared team account.",
                "I'll keep this on the shared team account until a specific teammate is set up.",
            ],
            'agent.took_task' => self::agentTookTask($role),
            'agent.executing' => self::agentExecuting($role),
            'agent.completed' => self::agentCompleted($role),
            'agent.failed' => self::agentFailed($role),
            'agent.stopped' => [
                'I stopped because someone asked me to halt this run.',
                "I'm stepping away from this — the run was stopped on purpose.",
            ],
            'agent.parse_retry' => [
                "My last reply didn't come back in the right shape. Trying again.",
                "That wasn't the format we needed — I'll resend in a moment.",
            ],
            'agent.parse_exhausted' => [
                "I couldn't get my reply into the right shape, even after several tries.",
                'I gave up trying to format that one after a few attempts.',
            ],
            'delegation.dispatched' => self::delegationDispatched($context, $role),
            'delegation.retry' => [
                "The teammate I asked for isn't around — I'll try a different one.",
                "That hand-off didn't work, so I'm looking for another teammate to help.",
            ],
            'delegation.exhausted' => [
                'I tried a few hand-offs and none worked out, so I had to stop here.',
                "No one I asked could take this on, so I've paused.",
            ],
            'delegator.resumed', 'delegator.resumed_inline' => [
                "My teammate's piece is done, so I'm picking the rest back up.",
                'Got what I needed from the other teammate — continuing now.',
            ],
            'delegate.spawned' => [
                "I'm jumping in to help out with a piece another teammate asked about.",
                'Taking on a hand-off from another teammate now.',
            ],
            'worker.resumed' => [
                'Thanks for the reply — picking this back up now.',
                "I'm getting going again on this.",
            ],
            'awaiter.paused' => self::awaiterPaused($context),
            'awaiter.resumed', 'awaiter.short_circuit' => [
                "The piece I was waiting on is ready, so I'm continuing.",
                "I've got what I needed from the other teammate — moving on.",
            ],
            'awaiter.rejected' => [
                "I tried to wait on another piece, but it didn't work out.",
                "I couldn't pause the way I wanted to, so I had to stop.",
            ],
            'run.started' => [
                "I've kicked off the work on this task.",
                "I'm started — going to keep you posted as I go.",
            ],
            'run.finalising' => [
                'All the pieces are in — wrapping things up now.',
                'Closing this out and getting it ready for review.',
            ],
            'run.completed' => [
                'All the work is wrapped up.',
                "I'm done — everything's in place.",
            ],
            'run.stopped' => [
                "I've stopped this run as requested.",
                'Pausing this for now — stopped on purpose.',
            ],
            'run.aborted_external_done' => [
                "Looks like someone moved this to Done outside of here, so I've closed it on my side too.",
                "This was marked Done elsewhere — I've wrapped it up here as well.",
            ],
            'run.restarted' => [
                "I'm starting this one over from the top.",
                'Kicking this off again fresh.',
            ],
            'pr.opened' => [
                "I've opened a pull request with the code change so someone can take a look.",
                "There's a pull request up for review now.",
            ],
            'pr.skipped' => [
                "There weren't any code changes to share, so I didn't open a pull request.",
                'Nothing to ship from disk — no pull request needed.',
            ],
            'pr.failed' => [
                "I tried to open a pull request but it didn't go through.",
                "Couldn't get the pull request open — I've made a note of it.",
            ],
            'task.labels.stripped' => [
                'I cleared the routing labels off this task now that the work is wrapped up.',
                "I've taken the routing labels off so this doesn't get picked back up by mistake.",
            ],
            'task.unassigned' => [
                "I've cleared the assignee since the work is wrapped up.",
                'No one is assigned to this anymore — the work is done.',
            ],
            'task.assign.failed' => [
                "I tried to set an assignee but it didn't go through.",
                "The assignee update didn't take — I'll move on for now.",
            ],
            'task.unassign.failed' => [
                "I tried to clear the assignee but it didn't go through.",
                "Couldn't unset the assignee — leaving it as-is.",
            ],
            'task.transition.failed' => self::taskTransitionFailed($context),
            'worktree.create.failed' => [
                "I ran into a hiccup setting up the workspace, so I'm using the next-best option.",
                "Couldn't get a fresh workspace going — falling back to the regular one.",
            ],
            'worktree.removed' => [
                'I cleaned up the temporary workspace.',
                'Tidied up the workspace I was using.',
            ],
            'worktree.retained' => [
                "I'm keeping the workspace around for now so it can be looked at later.",
                "Leaving the workspace in place so it's easier to inspect.",
            ],
            'worktree.remove.failed' => [
                "I couldn't clean up the temporary workspace — I'll try again next time.",
                "Workspace cleanup didn't finish — I've made a note of it.",
            ],
            'worktree.merged.sweep.failed' => [
                "I couldn't sweep up old workspaces — I'll try again later.",
                "Cleanup of old workspaces didn't go through — moving on.",
            ],
            'clarification.requested' => self::clarificationRequested($role),
            'telegram.notify_paused.exception', 'telegram.notify_failed.exception' => [
                "I tried to send a heads-up over chat but it didn't go through.",
                "My chat notification didn't make it — keeping things moving anyway.",
            ],
            default => [],
        };
    }

    /**
     * @param  array<string,mixed>  $context
     * @return list<string>
     */
    private static function taskTransitioned(array $context): array
    {
        $to = self::stringOrNull($context['to_status'] ?? null);
        $lc = $to !== null ? strtolower($to) : '';

        if ($lc === 'in progress') {
            return [
                "I've marked this as In Progress so everyone knows we're actively on it.",
                "Moved this to In Progress — we're working on it now.",
                "Setting this to In Progress so it's clear we're underway.",
            ];
        }
        if ($lc === 'done') {
            return [
                "All wrapped up — I've closed this as Done.",
                "Done. The work is finished and I've closed this out.",
                "I've marked this as Done now that everything's in.",
            ];
        }
        if ($lc === 'blocked') {
            return [
                "I'm pausing this as Blocked until we can sort out what's in the way.",
                'Setting this to Blocked for now — something needs sorting before I can keep going.',
            ];
        }
        if ($to !== null && $to !== '') {
            return [
                "I've updated the status to {$to}.",
                "Moved this over to {$to}.",
            ];
        }

        return [
            "I've updated the task status.",
            'I bumped this to a new status.',
        ];
    }

    /**
     * @param  array<string,mixed>  $context
     * @return list<string>
     */
    private static function taskAssigned(array $context): array
    {
        $assignee = self::stringOrNull($context['role'] ?? null);
        $assignee = $assignee !== null ? strtolower($assignee) : '';

        // Spoken in first person by the assignee — the row's badge already
        // shows that role, so the sentence shouldn't address the role in
        // the second person ("your turn") as if someone else is talking
        // to them.
        return match ($assignee) {
            'pm' => [
                "Now it's my turn — I'll take a look and plan this out.",
                'On me now — going to break this down for the team.',
                'Got it — picking this up to put a plan together.',
            ],
            'backend' => [
                "Now it's my turn — taking on the back-end side.",
                'On me now — diving into the server-side work.',
                "Got it — I'll pick up the back-end pieces.",
            ],
            'frontend' => [
                "Now it's my turn — picking up the screen-side work.",
                "On me now — I'll take care of what the user sees.",
                "Got it — I'll handle the front-end pieces.",
            ],
            'qa' => [
                "Now it's my turn — about to give this a thorough look.",
                "On me now — I'll walk through this from a user's point of view.",
                "Got it — I'll put this through its paces.",
            ],
            'security' => [
                "Now it's my turn — starting my security review.",
                'On me now — taking a security pass over this.',
                "Got it — I'll look this over from a security angle.",
            ],
            default => [
                "It's my turn now.",
                'Picking this up on my end.',
            ],
        };
    }

    /** @return list<string> */
    private static function pmPlanning(?string $previousAction): array
    {
        if ($previousAction === 'task.assigned') {
            return [
                "Got it. I'll read through what's being asked and break it down.",
                'On it — let me take a first pass and split the work up.',
                "Thanks — I'll work through this and figure out who does what.",
            ];
        }

        return [
            "I'm reading the task and working out a plan for it.",
            'Going through this now so I can hand pieces off to the team.',
            'Taking a look through the task and figuring out the next steps.',
        ];
    }

    /** @return list<string> */
    private static function commentPosted(?string $role): array
    {
        if ($role !== null && strtolower($role) === 'pm') {
            return [
                "I left a quick note on the ticket so everyone's in the loop.",
                'Just added an update to keep the ticket current.',
                'Posted a short update on the ticket.',
            ];
        }

        return [
            'I added an update on the ticket.',
            'Just posted a quick note on the ticket.',
            "Left an update on the ticket so it's all in one place.",
        ];
    }

    /** @return list<string> */
    private static function agentTookTask(?string $role): array
    {
        return match ($role) {
            'backend' => [
                'I picked this up — diving into the back-end side now.',
                "I'm on it. Starting on the server-side pieces.",
                'Got this — opening it up and getting going.',
            ],
            'frontend' => [
                'I picked this up — starting on the screen side now.',
                "I'm on it. Getting the UI side going.",
                'Got this one — taking a look at what needs to change on screen.',
            ],
            'qa' => [
                'I took the task — going to put it through its paces.',
                "I've got this one. Starting my checks now.",
                'On it — about to walk through this end-to-end.',
            ],
            'security' => [
                'I picked this up — starting my security review.',
                "I've got this one. Taking a security pass now.",
                'On it — looking this over from a security angle.',
            ],
            'pm' => [
                'Taking this on — going to plan it out.',
                "I'll handle this — breaking it down now.",
                "I've got this one. Starting the planning step.",
            ],
            default => [
                'I took the task and started working on it.',
                "I'm on it.",
                "I picked this up and I'm getting going.",
            ],
        };
    }

    /** @return list<string> */
    private static function agentExecuting(?string $role): array
    {
        return match ($role) {
            'backend' => [
                "I'm in it — working through the back-end changes now.",
                'Heads down on the server side at the moment.',
            ],
            'frontend' => [
                "I'm in it — making the screen changes now.",
                'Working through the UI side right now.',
            ],
            'qa' => [
                "I'm walking through this and noting what I see.",
                "Running my checks now — I'll come back with what I find.",
            ],
            'security' => [
                "I'm going through this from a security angle now.",
                'Working through the security review at the moment.',
            ],
            'pm' => [
                "I'm thinking through this now and figuring out the breakdown.",
                'Working through the plan at the moment.',
            ],
            default => [
                "I'm working on it now.",
                "On it — I'll be back shortly.",
            ],
        };
    }

    /** @return list<string> */
    private static function agentCompleted(?string $role): array
    {
        return match ($role) {
            'backend' => [
                "I've finished my part of the change on the back-end side.",
                'All done on my end — the back-end work is in.',
                'My piece of this is wrapped up.',
            ],
            'frontend' => [
                "I've finished the changes on the screen side.",
                'Done with my piece — the UI changes are in.',
                'All wrapped up on the front-end side.',
            ],
            'qa' => [
                "I've reviewed and checked the task — nothing looks off to me.",
                "I'm finished with my checks. It behaves the way I'd expect.",
                "Done with my pass — I'd say this is ready.",
            ],
            'security' => [
                "I've finished my security review — nothing jumped out as a blocker.",
                "Done with my security pass. I didn't see anything that should hold us up.",
                "Wrapped my review — I've noted a couple of things worth keeping an eye on.",
            ],
            'pm' => [
                "I've finished planning and handed the pieces off to the team.",
                "I'm done with my piece — the team has their parts now.",
            ],
            default => [
                "I've finished my piece of this.",
                'All done on my end.',
            ],
        };
    }

    /** @return list<string> */
    private static function agentFailed(?string $role): array
    {
        return match ($role) {
            'qa' => [
                "I hit something I couldn't resolve while checking this — I've left the details.",
                "I had to stop my checks — something's not lining up.",
            ],
            default => [
                "I ran into a problem I couldn't get past, so I had to stop.",
                "Something went wrong on my end — I've left a note about what happened.",
            ],
        };
    }

    /** @return list<string> */
    private static function clarificationRequested(?string $role): array
    {
        return match ($role) {
            'qa' => [
                'Before I sign off, I want to double-check a couple of things with you.',
                "Quick question first — I'd like to confirm something before I finalise.",
            ],
            default => [
                'I want to confirm a couple of things before I keep going.',
                "Quick question first so I can make sure I'm doing the right thing.",
                "Pausing for a moment — I have a question I'd like to clear up first.",
            ],
        };
    }

    /**
     * @param  array<string,mixed>  $context
     * @return list<string>
     */
    private static function delegationDispatched(array $context, ?string $role): array
    {
        $to = self::stringOrNull($context['to'] ?? null);
        $target = $to !== null ? ActorName::brand($to) : 'a teammate';

        if ($target === 'Coforge') {
            return [
                "I'm asking a teammate to step in for a piece I can't do.",
                'Handing off a piece to another teammate now.',
            ];
        }

        return [
            "I'm asking the {$target} to step in for a piece of this.",
            "Handing a piece of this over to the {$target}.",
            "Pulling in the {$target} to help with part of this.",
        ];
    }

    /**
     * @param  array<string,mixed>  $context
     * @return list<string>
     */
    private static function awaiterPaused(array $context): array
    {
        $waitOn = self::stringOrNull($context['wait_on'] ?? null);

        if ($waitOn !== null) {
            return [
                "I'm waiting on another piece of the work to finish before I keep going.",
                'Pausing for now — I need another piece of the work to land first.',
            ];
        }

        return [
            "I'm pausing until another piece of the work is ready.",
            'Holding off for a moment so a related piece can land first.',
        ];
    }

    /**
     * @param  array<string,mixed>  $context
     * @return list<string>
     */
    private static function taskTransitionFailed(array $context): array
    {
        $to = self::stringOrNull($context['to_status'] ?? null);
        if ($to !== null && $to !== '') {
            return [
                "I tried to move this to {$to} but it didn't go through.",
                "Couldn't update the status to {$to} — I'll move on for now.",
            ];
        }

        return [
            "I tried to update the status but it didn't go through.",
            "The status update didn't take this time.",
        ];
    }

    private static function fallback(string $action, ?string $role): string
    {
        if ($action === '') {
            return 'I just posted a quick update.';
        }

        $paraphrase = self::humanize($action);

        // No role prefix and no "System" — the badge column carries the
        // speaker. The sentence stays in first person ("I just …") so it
        // reads like a teammate talking, not a state machine.
        return "I just {$paraphrase}.";
    }

    private static function humanize(string $action): string
    {
        $lower = strtolower($action);
        $spaced = preg_replace('/[._]+/', ' ', $lower) ?? $lower;
        $spaced = preg_replace('/\s+/', ' ', $spaced) ?? $spaced;

        return trim($spaced);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Formatting;

use App\Agents\Role;

/**
 * Builders for the user-facing Jira comments the system posts on
 * behalf of an agent. Every body is first-person, plain-language, and
 * free of tool output, file paths, branch names, role tags, or the
 * "[ai-team]" prefix.
 *
 * Each builder keeps multiple wording variants and picks one at
 * random per call, so the ticket reporter doesn't see the same
 * sentence over and over. PR descriptions stay technical and are
 * still built in FinalizeRun — not here.
 */
final class JiraCommentFormatter
{
    public static function pickup(Role $author): string
    {
        return self::pick(self::pickupVariants($author, resuming: false));
    }

    public static function resumeAfterClarification(Role $author): string
    {
        return self::pick(self::pickupVariants($author, resuming: true));
    }

    public static function pmClarification(string $question): string
    {
        $opener = self::pick([
            'Before I start planning this, I want to make sure I get it right.',
            "Quick check before I dive in — I'd like to confirm a couple of things.",
            'Before I lay out the plan, can you confirm a few details with me?',
        ]);

        return self::clarificationBody($opener, $question);
    }

    public static function workerClarification(Role $author, string $question): string
    {
        $actor = ActorName::format($author->value);

        $opener = self::pick(match ($author) {
            Role::Qa => [
                "Before I run my checks, I'd like to confirm a couple of things with you.",
                'Quick check first — can you confirm something before I finalise?',
                "Before I sign off, I want to make sure I'm looking at the right thing.",
            ],
            Role::Security => [
                "Before I sign off on this, I want to double-check what's expected.",
                'Quick security check first — can you confirm a detail with me?',
            ],
            default => [
                "Before I keep going, I want to make sure I'm building the right thing.",
                'Quick check before I push on — can you clear something up for me?',
                "Pausing for a moment — I have a question I'd like to clear up first.",
            ],
        });

        return self::clarificationBody("This is the {$actor}. {$opener}", $question);
    }

    public static function workerCompletion(Role $author): string
    {
        return self::pick(match ($author) {
            Role::Backend => [
                "I've finished my part of the change. The back-end side is in and ready to try.",
                "Done with my piece on the back-end. Give it a try whenever you're ready.",
                'Wrapped my part of this. The back-end work is in — let me know how it looks.',
            ],
            Role::Frontend => [
                "I've finished the changes on the screen side. You should see the new behaviour next time you load the page.",
                'Done with my UI piece — try it out next time you load the page.',
                'Wrapped my front-end work. The screen should reflect the change now.',
            ],
            Role::Qa => [
                "I've reviewed and checked the task — nothing looks off to me. I'm finished.",
                "I've gone through this end-to-end. It behaves the way I'd expect, and I'm done with my pass.",
                "I'm finished with my checks. It looks right to me — happy to take another pass if anything comes up.",
            ],
            Role::Security => [
                "I've finished my security review. I didn't see anything that should block us.",
                "Done with my security pass. Nothing blocking — I've noted a couple of things worth watching.",
                "I've wrapped my review. Nothing concerning jumped out.",
            ],
            Role::ProjectManager => [
                "I've wrapped up my piece of this and the team has the rest.",
                'Done with my planning piece — the team is on their parts now.',
            ],
        });
    }

    /**
     * @param  list<string>  $prUrls
     */
    public static function finishedSummary(string $issueKey, string $reviewStatus, array $prUrls): string
    {
        $opener = self::pick([
            "I've finished the work for this task and moved it to {$reviewStatus}.",
            "All done — the work is wrapped up and I've moved this to {$reviewStatus}.",
            "I'm finished with this. It's in {$reviewStatus} now, ready for a look.",
        ]);

        $effect = self::pick([
            'You should be able to try the change now and see it behave the way it was described.',
            'Give it a try whenever you have a moment — it should behave the way we talked about.',
            "Have a play with it when you can; it should do what you'd expect.",
        ]);

        $check = self::pick([
            'A teammate reviewed the change end-to-end before I handed it over, so it should be in good shape.',
            "It's been looked over by another teammate before this hand-off, so it should be solid.",
            'Another teammate gave it a once-over before I closed it out.',
        ]);

        $sentences = [$opener, $effect, $check];

        if ($prUrls !== []) {
            $sentences[] = count($prUrls) === 1
                ? self::pick([
                    "The code change is ready for review in the linked pull request: {$prUrls[0]}.",
                    "You'll find the code change for review here: {$prUrls[0]}.",
                ])
                : 'The code changes are ready for review in the linked pull requests: '.self::prList($prUrls).'.';
        }

        return implode(' ', $sentences);
    }

    public static function assigneeCleared(): string
    {
        return self::pick([
            "I've cleared the assignee on this task now that the work is wrapped up.",
            'Cleared the assignee — the work is done.',
            "No one is assigned to this anymore now that I'm finished.",
        ]);
    }

    /**
     * @param  list<string>  $variants
     */
    private static function pick(array $variants): string
    {
        if ($variants === []) {
            return '';
        }
        if (count($variants) === 1) {
            return $variants[0];
        }

        return $variants[random_int(0, count($variants) - 1)];
    }

    /**
     * @return list<string>
     */
    private static function pickupVariants(Role $author, bool $resuming): array
    {
        if ($resuming) {
            return match ($author) {
                Role::ProjectManager => [
                    "Thanks for the reply — I'm picking this back up and starting to plan it out for the team.",
                    'Got your reply, thank you — back on this and putting the plan together.',
                    'Thanks for clearing that up. Picking this back up now.',
                ],
                Role::Backend => [
                    'Backend Engineer here — thanks for the reply. Picking this back up on the back-end side.',
                    'Backend Engineer back on this — thanks for the answer.',
                    'Thanks for the reply. The Backend Engineer is back on this now.',
                ],
                Role::Frontend => [
                    'Frontend Engineer here — thanks for the reply. Picking this back up on the screen side.',
                    'Frontend Engineer back on this — thanks for the answer.',
                    'Thanks for the reply. The Frontend Engineer is back on this now.',
                ],
                Role::Qa => [
                    'QA Engineer here — thanks for the reply. Picking my checks back up.',
                    'QA Engineer back on this — thanks for clearing that up.',
                ],
                Role::Security => [
                    'Security Engineer here — thanks for the reply. Picking the review back up.',
                    'Security Engineer back on this — thanks for the answer.',
                ],
            };
        }

        return match ($author) {
            Role::ProjectManager => [
                "Thanks for raising this — I'm taking a look now and will plan out how the team should tackle it.",
                "Project Manager here — I'm reading through this and putting a plan together.",
                "On it — I'll break this down for the team and we'll get going.",
            ],
            Role::Backend => [
                "Backend Engineer here — I'm taking this on and getting started on the back-end side.",
                "Backend Engineer checking in. I've got this and I'm starting on the server side now.",
                'On it — Backend Engineer here. Diving into the back-end work.',
            ],
            Role::Frontend => [
                "Frontend Engineer here — I'm taking this on and getting started on the screen side.",
                "Frontend Engineer checking in. I've got this and I'm starting on the UI work.",
                'On it — Frontend Engineer here. Looking at what needs to change on screen.',
            ],
            Role::Qa => [
                "QA Engineer here — I'm taking this on and will let you know how it looks.",
                "QA Engineer checking in. I've got this and I'm about to walk through it.",
                'On it — QA Engineer here. Starting my checks now.',
            ],
            Role::Security => [
                "Security Engineer here — I'm taking this on and starting my review.",
                "Security Engineer checking in. I've got this and I'm starting the security pass.",
                'On it — Security Engineer here. Looking this over from a security angle.',
            ],
        };
    }

    /**
     * @param  list<string>  $prUrls
     */
    private static function prList(array $prUrls): string
    {
        if (count($prUrls) === 1) {
            return $prUrls[0];
        }

        $last = array_pop($prUrls);

        return implode(', ', $prUrls).' and '.$last;
    }

    private static function clarificationBody(string $opener, string $question): string
    {
        $questions = self::splitQuestions($question);

        if (count($questions) <= 1) {
            $single = $questions[0] ?? trim($question);
            $single = self::ensureQuestionMark($single);

            return $single === ''
                ? $opener
                : "{$opener} {$single}";
        }

        $lines = [];
        $i = 1;
        foreach ($questions as $q) {
            $clean = self::ensureQuestionMark($q);
            $lines[] = $i.') '.$clean;
            $i++;
        }

        $lead = self::pick([
            'Could you confirm:',
            "Just a couple of things I'd like to nail down:",
            "Here's what I'd like to clear up:",
        ]);

        return $opener."\n\n".$lead."\n".implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private static function splitQuestions(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $lines = preg_split('/\r?\n+/', $raw) ?: [];
        $items = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $stripped = preg_replace('/^(\d+[\.\)]|[\-\*•])\s+/u', '', $trimmed) ?? $trimmed;
            $items[] = trim($stripped);
        }

        if (count($items) === 1 && substr_count($items[0], '?') > 1) {
            $sentences = preg_split('/(?<=\?)\s+/', $items[0]) ?: [$items[0]];
            $items = array_values(array_filter(array_map('trim', $sentences), static fn ($s) => $s !== ''));
        }

        return array_slice($items, 0, 3);
    }

    private static function ensureQuestionMark(string $sentence): string
    {
        $sentence = rtrim(trim($sentence), '.;,');
        if ($sentence === '') {
            return '';
        }
        if (! str_ends_with($sentence, '?')) {
            $sentence .= '?';
        }

        return $sentence;
    }
}

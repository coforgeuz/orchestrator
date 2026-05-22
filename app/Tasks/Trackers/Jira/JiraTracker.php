<?php

declare(strict_types=1);

namespace App\Tasks\Trackers\Jira;

use App\Agents\Role;
use App\Jira\AdfBuilder;
use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Support\AiTeamLog;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\TaskComment;
use App\Tasks\TaskItem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Jira adapter. Maps the v3 search/comment/transition endpoints to the
 * generic TaskTracker contract and hydrates TaskItem from Jira's payload.
 *
 * No business logic lives here beyond the API mapping; orchestration,
 * polling, and de-duplication sit in tracker-agnostic layers.
 */
final class JiraTracker implements TaskTracker
{
    /**
     * @param  list<string>  $fields
     * @param  list<string>  $minPriorities  case-insensitive Jira priority
     *                                       names to keep; [] = accept all.
     * @param  array<string, array{email?: string, token?: string, accountId?: string}>  $identities
     *                                                                                                Per-role Jira credentials keyed by Role->value. Used by
     *                                                                                                addComment() and assign() to route per-agent identity.
     *                                                                                                Missing/blank entries fall back to the service account.
     * @param  list<string>  $labels  Union of every agent label configured
     *                                on this project. Rendered into the
     *                                {labels} JQL token so labeled-but-
     *                                unassigned tickets still match.
     */
    public function __construct(
        private readonly AdfFlattener $adf,
        private readonly JqlBuilder $jql,
        private readonly string $baseUrl,
        private readonly string $email,
        private readonly string $token,
        private readonly string $projectKey,
        private readonly string $jqlTemplate,
        private readonly array $fields,
        private readonly int $maxResults,
        private readonly int $timeout,
        private readonly array $minPriorities = [],
        private readonly array $identities = [],
        private readonly string $accountId = '',
        private readonly array $labels = [],
    ) {}

    public function name(): string
    {
        return 'jira';
    }

    public function searchOpenTasks(): array
    {
        $jql = $this->jql->build($this->jqlTemplate, [
            'project' => $this->projectKey,
            'assignees' => $this->renderAssigneeList(),
            'labels' => $this->renderLabelList(),
        ]);

        $response = $this->client()
            ->get($this->baseUrl.'/rest/api/3/search/jql', [
                'jql' => $jql,
                'fields' => implode(',', $this->fields),
                'maxResults' => $this->maxResults,
            ])
            ->throw();

        $issues = (array) data_get($response->json(), 'issues', []);

        $items = array_map(
            fn (array $raw): TaskItem => $this->mapIssue($raw),
            $issues,
        );

        if ($this->minPriorities !== []) {
            $allowed = array_map('strtolower', $this->minPriorities);
            $items = array_filter(
                $items,
                static fn (TaskItem $i): bool => in_array(strtolower($i->priority), $allowed, true),
            );
        }

        // Defensive in-process sort — Highest → Lowest, then created ASC for
        // stability. Jira's ORDER BY usually does this already, but custom
        // workflows or other trackers may not.
        $items = array_values($items);
        usort(
            $items,
            static fn (TaskItem $a, TaskItem $b): int => self::priorityRank($a->priority) <=> self::priorityRank($b->priority)
        );

        return $items;
    }

    /**
     * Comma-separated quoted accountIds for the {assignees} JQL token —
     * service account first, then every per-agent identity that has an
     * accountId. Falls back to currentUser() when none are configured so
     * a half-set-up project still polls something useful.
     */
    private function renderAssigneeList(): string
    {
        $ids = [];
        if (trim($this->accountId) !== '') {
            $ids[] = trim($this->accountId);
        }
        foreach ($this->identities as $identity) {
            $aid = trim((string) ($identity['accountId'] ?? ''));
            if ($aid !== '' && ! in_array($aid, $ids, true)) {
                $ids[] = $aid;
            }
        }
        if ($ids === []) {
            return 'currentUser()';
        }

        return implode(', ', array_map(static fn (string $id): string => '"'.$id.'"', $ids));
    }

    /**
     * Comma-separated quoted labels for the {labels} JQL token. When no
     * agent labels are configured on the project, returns a sentinel
     * string that won't match any real ticket — keeps `labels in (...)`
     * syntactically valid without widening the search.
     */
    private function renderLabelList(): string
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($l): string => is_string($l) ? trim($l) : '',
            $this->labels,
        ), static fn (string $l): bool => $l !== '')));

        if ($clean === []) {
            return '"__ai_team_no_labels__"';
        }

        return implode(', ', array_map(static fn (string $l): string => '"'.$l.'"', $clean));
    }

    /**
     * Lower rank = higher urgency. Unknown priorities sort after all known
     * ones (rank 99) so they don't accidentally jump the queue.
     */
    private static function priorityRank(string $name): int
    {
        return match (strtolower(trim($name))) {
            'highest', 'blocker' => 1,
            'high', 'critical' => 2,
            'medium', 'normal' => 3,
            'low' => 4,
            'lowest', 'trivial' => 5,
            default => 99,
        };
    }

    public function getTransitions(string $taskId): array
    {
        $response = $this->client()
            ->get($this->baseUrl."/rest/api/3/issue/{$taskId}/transitions")
            ->throw();

        $rows = (array) data_get($response->json(), 'transitions', []);

        // Expose both the transition's display name (the button label) and
        // the destination status name so callers can match by either —
        // Jira workflows often differ ("Move to Review" vs status "In Review").
        return array_values(array_map(
            static fn (array $t): array => [
                'id' => (string) ($t['id'] ?? ''),
                'name' => (string) ($t['name'] ?? ''),
                'to_name' => (string) data_get($t, 'to.name', ''),
            ],
            $rows,
        ));
    }

    public function transition(string $taskId, string $targetStatusName): void
    {
        $needle = mb_strtolower(trim($targetStatusName), 'UTF-8');
        $transitions = $this->getTransitions($taskId);

        $match = $this->findTransition($transitions, $needle, exact: true)
            ?? $this->findTransition($transitions, $needle, exact: false);

        if ($match !== null) {
            $this->client()
                ->post($this->baseUrl."/rest/api/3/issue/{$taskId}/transitions", [
                    'transition' => ['id' => $match['id']],
                ])
                ->throw();

            return;
        }

        $available = implode(', ', array_map(
            static fn (array $t): string => "{$t['name']} → {$t['to_name']}",
            $transitions,
        )) ?: '(none)';

        throw new RuntimeException(
            "No transition matching '{$targetStatusName}' available for task {$taskId}. "
            ."Available: {$available}."
        );
    }

    /**
     * @param  list<array{id:string,name:string,to_name:string}>  $transitions
     */
    private function findTransition(array $transitions, string $needle, bool $exact): ?array
    {
        foreach ($transitions as $t) {
            $name = mb_strtolower($t['name'], 'UTF-8');
            $to = mb_strtolower($t['to_name'], 'UTF-8');

            if ($exact) {
                if ($name === $needle || $to === $needle) {
                    return $t;
                }
            } else {
                if ($needle !== '' && (mb_stripos($name, $needle, 0, 'UTF-8') !== false || mb_stripos($to, $needle, 0, 'UTF-8') !== false)) {
                    return $t;
                }
            }
        }

        return null;
    }

    public function addComment(string $taskId, string $body, ?Role $author = null): void
    {
        $this->client($author)
            ->post($this->baseUrl."/rest/api/3/issue/{$taskId}/comment", [
                'body' => (new AdfBuilder)->fromText($body),
            ])
            ->throw();
    }

    /**
     * Assign the issue to $assignee. The API call is made through
     * $author's client when configured (so Jira shows that agent as
     * the assigner in the activity log); otherwise it falls back to
     * the service account. Logs and skips when no accountId is
     * configured for $assignee — assignment is best-effort.
     */
    public function assign(string $taskId, Role $assignee, ?Role $author = null): void
    {
        $roleAccountId = trim((string) ($this->identities[$assignee->value]['accountId'] ?? ''));
        $accountId = $roleAccountId !== '' ? $roleAccountId : trim($this->accountId);

        if ($accountId === '') {
            AiTeamLog::warning('[ai-team] jira assign skipped (no accountId configured)', [
                'issue_key' => $taskId,
                'assignee' => $assignee->value,
            ]);

            return;
        }

        if ($roleAccountId === '') {
            AiTeamLog::info('[ai-team] jira assign falling back to service accountId', [
                'action' => 'jira_assign_falling_back_to_service_accountid',
                'issue_key' => $taskId,
                'assignee' => $assignee->value,
            ]);
        }

        $this->client($author)
            ->put($this->baseUrl."/rest/api/3/issue/{$taskId}/assignee", [
                'accountId' => $accountId,
            ])
            ->throw();
    }

    /**
     * Page through /rest/api/3/project/search and return every project the
     * configured credentials can see. Jira Cloud caps page size at 50 and
     * exposes pagination via {startAt, total, isLast}; we read until isLast
     * or until we hit a hard cap so a runaway tenant can't hang the form
     * load. Service-account creds only — agent identities don't matter for
     * a workspace-wide listing.
     */
    public function listProjects(): array
    {
        $out = [];
        $startAt = 0;
        $perPage = 50;
        $hardCap = 1000;

        while (count($out) < $hardCap) {
            $response = $this->client()
                ->get($this->baseUrl.'/rest/api/3/project/search', [
                    'startAt' => $startAt,
                    'maxResults' => $perPage,
                    'orderBy' => 'name',
                ])
                ->throw();

            $payload = $response->json();
            $values = (array) data_get($payload, 'values', []);

            foreach ($values as $row) {
                $key = trim((string) data_get($row, 'key', ''));
                $name = trim((string) data_get($row, 'name', ''));
                if ($key === '') {
                    continue;
                }
                $out[] = ['key' => $key, 'name' => $name !== '' ? $name : $key];
            }

            $fetched = count($values);
            if ($fetched === 0) {
                break;
            }
            $startAt += $fetched;

            // Trust isLast when Jira provides it; otherwise fall back to
            // "fewer than perPage means done" so trackers that omit the
            // field can't trigger an infinite loop.
            $isLast = data_get($payload, 'isLast');
            if ($isLast === true || ($isLast === null && $fetched < $perPage)) {
                break;
            }
        }

        return $out;
    }

    public function unassign(string $taskId): void
    {
        $this->client()
            ->put($this->baseUrl."/rest/api/3/issue/{$taskId}/assignee", [
                'accountId' => null,
            ])
            ->throw();
    }

    public function isResolved(string $taskId): bool
    {
        $response = $this->client()
            ->get($this->baseUrl."/rest/api/3/issue/{$taskId}", [
                'fields' => 'status',
            ])
            ->throw();

        $category = strtolower((string) data_get($response->json(), 'fields.status.statusCategory.key', ''));

        return $category === 'done';
    }

    /**
     * Drop labels via Jira's atomic update operation. Runs as the
     * service account. Each label is sent as its own `remove` op so a
     * label that's already missing on the issue is a no-op rather than
     * an error.
     */
    public function removeLabels(string $taskId, array $labels): void
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($l): string => is_string($l) ? trim($l) : '',
            $labels,
        ), static fn (string $l): bool => $l !== '')));

        if ($clean === []) {
            return;
        }

        try {
            $this->client()
                ->put($this->baseUrl."/rest/api/3/issue/{$taskId}", [
                    'update' => [
                        'labels' => array_map(
                            static fn (string $l): array => ['remove' => $l],
                            $clean,
                        ),
                    ],
                ])
                ->throw();
        } catch (\Throwable $e) {
            AiTeamLog::warning("[ai-team] jira removeLabels failed: {$e->getMessage()}", [
                'issue_key' => $taskId,
                'labels' => $clean,
                'exception' => $e::class,
            ]);
        }
    }

    private function mapIssue(array $raw): TaskItem
    {
        $fields = $raw['fields'] ?? [];
        $key = (string) ($raw['key'] ?? '');

        $rawComments = data_get($fields, 'comment.comments', []);
        $comments = array_map(
            fn (array $c): TaskComment => new TaskComment(
                author: (string) data_get($c, 'author.displayName', 'unknown'),
                createdAt: (string) ($c['created'] ?? ''),
                body: trim($this->adf->toText($c['body'] ?? null)),
            ),
            is_array($rawComments) ? $rawComments : [],
        );

        $description = trim($this->adf->toText($fields['description'] ?? null));

        $rawLabels = $fields['labels'] ?? [];
        $labels = array_values(array_filter(array_map(
            static fn ($l): string => is_string($l) ? trim($l) : '',
            is_array($rawLabels) ? $rawLabels : [],
        ), static fn (string $l): bool => $l !== ''));

        // Fingerprint folds labels and the issue's `updated` timestamp in so
        // re-labeling, description edits, and other field changes on a
        // previously-seen ticket all re-trigger the poller.
        // statuscategorychangedate alone only changes on status moves.
        $sortedLabels = $labels;
        sort($sortedLabels, SORT_STRING);
        $fingerprint = (string) ($fields['statuscategorychangedate'] ?? '')
            .'|updated:'.(string) ($fields['updated'] ?? '')
            .'|labels:'.implode(',', array_map('strtolower', $sortedLabels));

        return new TaskItem(
            id: $key,
            projectId: strtoupper(strtok($key, '-') ?: ''),
            title: (string) ($fields['summary'] ?? ''),
            description: $description !== '' ? $description : '(no description)',
            type: (string) data_get($fields, 'issuetype.name', ''),
            priority: (string) data_get($fields, 'priority.name', ''),
            assignee: (string) data_get($fields, 'assignee.displayName', 'Unassigned'),
            status: (string) data_get($fields, 'status.name', ''),
            changeFingerprint: $fingerprint,
            comments: $comments,
            tracker: 'jira',
            assigneeAccountId: (string) data_get($fields, 'assignee.accountId', ''),
            labels: $labels,
        );
    }

    /**
     * Resolve the HTTP client for this call. When $author is provided
     * and that role has email+token configured, basic-auth uses that
     * agent's credentials so the comment posts under their Jira
     * account. Otherwise we fall back to the service account (search,
     * transitions, unassign, and any role missing an identity).
     */
    private function client(?Role $author = null): PendingRequest
    {
        [$email, $token] = $this->resolveCredentials($author);

        return Http::withBasicAuth($email, $token)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout($this->timeout)
            // Jira Cloud's /search/jql occasionally stalls; retry transient
            // network/5xx failures so a single hiccup doesn't kill the tick.
            ->retry(3, 1000, function (\Throwable $e): bool {
                if ($e instanceof ConnectionException) {
                    return true;
                }
                if ($e instanceof RequestException) {
                    $status = $e->response?->status() ?? 0;

                    return $status === 0 || $status === 408 || $status === 429 || $status >= 500;
                }

                return false;
            }, throw: false);
    }

    /**
     * @return array{0: string, 1: string} [email, token]
     */
    private function resolveCredentials(?Role $author): array
    {
        if ($author === null) {
            return [$this->email, $this->token];
        }

        $identity = $this->identities[$author->value] ?? null;
        $email = trim((string) ($identity['email'] ?? ''));
        $token = trim((string) ($identity['token'] ?? ''));

        if ($email === '' || $token === '') {
            return [$this->email, $this->token];
        }

        return [$email, $token];
    }
}

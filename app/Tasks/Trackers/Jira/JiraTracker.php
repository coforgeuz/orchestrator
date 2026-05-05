<?php

declare(strict_types=1);

namespace App\Tasks\Trackers\Jira;

use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\TaskComment;
use App\Tasks\TaskItem;
use Illuminate\Http\Client\PendingRequest;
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
    ) {}

    public function name(): string
    {
        return 'jira';
    }

    public function searchOpenTasks(): array
    {
        $jql = $this->jql->build($this->jqlTemplate, ['project' => $this->projectKey]);

        $response = $this->client()
            ->get($this->baseUrl . '/rest/api/3/search/jql', [
                'jql'        => $jql,
                'fields'     => implode(',', $this->fields),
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
            static fn (TaskItem $a, TaskItem $b): int
                => self::priorityRank($a->priority) <=> self::priorityRank($b->priority)
        );

        return $items;
    }

    /**
     * Lower rank = higher urgency. Unknown priorities sort after all known
     * ones (rank 99) so they don't accidentally jump the queue.
     */
    private static function priorityRank(string $name): int
    {
        return match (strtolower(trim($name))) {
            'highest', 'blocker' => 1,
            'high', 'critical'   => 2,
            'medium', 'normal'   => 3,
            'low'                => 4,
            'lowest', 'trivial'  => 5,
            default              => 99,
        };
    }

    public function getTransitions(string $taskId): array
    {
        $response = $this->client()
            ->get($this->baseUrl . "/rest/api/3/issue/{$taskId}/transitions")
            ->throw();

        $rows = (array) data_get($response->json(), 'transitions', []);

        // Expose both the transition's display name (the button label) and
        // the destination status name so callers can match by either —
        // Jira workflows often differ ("Move to Review" vs status "In Review").
        return array_values(array_map(
            static fn (array $t): array => [
                'id'      => (string) ($t['id'] ?? ''),
                'name'    => (string) ($t['name'] ?? ''),
                'to_name' => (string) data_get($t, 'to.name', ''),
            ],
            $rows,
        ));
    }

    public function transition(string $taskId, string $targetStatusName): void
    {
        $needle = strtolower(trim($targetStatusName));
        $transitions = $this->getTransitions($taskId);

        $match = $this->findTransition($transitions, $needle, exact: true)
            ?? $this->findTransition($transitions, $needle, exact: false);

        if ($match !== null) {
            $this->client()
                ->post($this->baseUrl . "/rest/api/3/issue/{$taskId}/transitions", [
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
            . "Available: {$available}."
        );
    }

    /**
     * @param  list<array{id:string,name:string,to_name:string}>  $transitions
     */
    private function findTransition(array $transitions, string $needle, bool $exact): ?array
    {
        foreach ($transitions as $t) {
            $name = strtolower($t['name']);
            $to   = strtolower($t['to_name']);

            if ($exact) {
                if ($name === $needle || $to === $needle) {
                    return $t;
                }
            } else {
                if ($needle !== '' && (str_contains($name, $needle) || str_contains($to, $needle))) {
                    return $t;
                }
            }
        }

        return null;
    }

    public function addComment(string $taskId, string $body): void
    {
        $this->client()
            ->post($this->baseUrl . "/rest/api/3/issue/{$taskId}/comment", [
                'body' => [
                    'type'    => 'doc',
                    'version' => 1,
                    'content' => [[
                        'type'    => 'paragraph',
                        'content' => [['type' => 'text', 'text' => $body]],
                    ]],
                ],
            ])
            ->throw();
    }

    public function unassign(string $taskId): void
    {
        $this->client()
            ->put($this->baseUrl . "/rest/api/3/issue/{$taskId}/assignee", [
                'accountId' => null,
            ])
            ->throw();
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

        return new TaskItem(
            id: $key,
            projectId: strtoupper(strtok($key, '-') ?: ''),
            title: (string) ($fields['summary'] ?? ''),
            description: $description !== '' ? $description : '(no description)',
            type: (string) data_get($fields, 'issuetype.name', ''),
            priority: (string) data_get($fields, 'priority.name', ''),
            assignee: (string) data_get($fields, 'assignee.displayName', 'Unassigned'),
            status: (string) data_get($fields, 'status.name', ''),
            changeFingerprint: (string) ($fields['statuscategorychangedate'] ?? ''),
            comments: $comments,
            tracker: 'jira',
        );
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth($this->email, $this->token)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout($this->timeout)
            // Jira Cloud's /search/jql occasionally stalls; retry transient
            // network/5xx failures so a single hiccup doesn't kill the tick.
            ->retry(3, 1000, function (\Throwable $e): bool {
                if ($e instanceof \Illuminate\Http\Client\ConnectionException) {
                    return true;
                }
                if ($e instanceof \Illuminate\Http\Client\RequestException) {
                    $status = $e->response?->status() ?? 0;
                    return $status === 0 || $status === 408 || $status === 429 || $status >= 500;
                }
                return false;
            }, throw: false);
    }
}

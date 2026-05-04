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

        return array_values(array_map(
            fn (array $raw): TaskItem => $this->mapIssue($raw),
            $issues,
        ));
    }

    public function getTransitions(string $taskId): array
    {
        $response = $this->client()
            ->get($this->baseUrl . "/rest/api/3/issue/{$taskId}/transitions")
            ->throw();

        $rows = (array) data_get($response->json(), 'transitions', []);

        return array_values(array_map(
            static fn (array $t): array => [
                'id'   => (string) ($t['id'] ?? ''),
                'name' => (string) data_get($t, 'to.name', $t['name'] ?? ''),
            ],
            $rows,
        ));
    }

    public function transition(string $taskId, string $targetStatusName): void
    {
        $needle = strtolower($targetStatusName);

        foreach ($this->getTransitions($taskId) as $t) {
            if (strtolower($t['name']) === $needle) {
                $this->client()
                    ->post($this->baseUrl . "/rest/api/3/issue/{$taskId}/transitions", [
                        'transition' => ['id' => $t['id']],
                    ])
                    ->throw();
                return;
            }
        }

        throw new RuntimeException(
            "No transition named '{$targetStatusName}' available for task {$taskId}."
        );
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
            ->timeout($this->timeout);
    }
}

<?php

declare(strict_types=1);

use App\Agents\Role;
use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Tasks\TaskItem;
use App\Tasks\Trackers\Jira\JiraTracker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * @param  array<string, array{email?: string, token?: string, accountId?: string}>  $identities
 */
function makeJiraTracker(array $identities = [], string $accountId = ''): JiraTracker
{
    return new JiraTracker(
        adf: new AdfFlattener,
        jql: new JqlBuilder,
        baseUrl: 'https://example.atlassian.net',
        email: 'me@example.com',
        token: 't',
        projectKey: 'TODO',
        jqlTemplate: 'project = {project} AND status = "To Do"',
        fields: ['summary', 'description', 'comment', 'statuscategorychangedate'],
        maxResults: 50,
        timeout: 5,
        minPriorities: [],
        identities: $identities,
        accountId: $accountId,
    );
}

it('searches and maps Jira issues to TaskItem DTOs', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/search/jql*' => Http::response([
            'issues' => [[
                'key' => 'TODO-1',
                'fields' => [
                    'summary' => 'Add filter',
                    'priority' => ['name' => 'Low'],
                    'statuscategorychangedate' => '2026-05-04T10:00:00.000+0000',
                ],
            ]],
        ]),
    ]);

    $items = makeJiraTracker()->searchOpenTasks();

    expect($items)->toHaveCount(1);
    expect($items[0])->toBeInstanceOf(TaskItem::class);
    expect($items[0]->id)->toBe('TODO-1');
    expect($items[0]->projectId)->toBe('TODO');
    expect($items[0]->priority)->toBe('Low');
    expect($items[0]->changeFingerprint)->toBe('2026-05-04T10:00:00.000+0000|updated:|labels:');
    expect($items[0]->tracker)->toBe('jira');

    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization')
        && str_contains(urldecode($r->url()), 'project = TODO'));
});

it('returns transitions list with id and target status name', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/transitions' => Http::response([
            'transitions' => [
                ['id' => '11', 'to' => ['name' => 'In Progress']],
                ['id' => '21', 'to' => ['name' => 'Review']],
            ],
        ]),
    ]);

    expect(makeJiraTracker()->getTransitions('TODO-1'))->toBe([
        ['id' => '11', 'name' => '', 'to_name' => 'In Progress'],
        ['id' => '21', 'name' => '', 'to_name' => 'Review'],
    ]);
});

it('transitions an issue by status name (case-insensitive)', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/transitions' => Http::sequence()
            ->push(['transitions' => [['id' => '21', 'to' => ['name' => 'Review']]]])
            ->push(['ok' => true]),
    ]);

    makeJiraTracker()->transition('TODO-1', 'review');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r->data() === ['transition' => ['id' => '21']]);
});

it('throws when no transition matches the requested status', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/transitions' => Http::response([
            'transitions' => [['id' => '11', 'to' => ['name' => 'In Progress']]],
        ]),
    ]);

    makeJiraTracker()->transition('TODO-1', 'Done');
})->throws(RuntimeException::class, "No transition matching 'Done'");

it('posts an ADF-wrapped comment body', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/comment' => Http::response(['ok' => true]),
    ]);

    makeJiraTracker()->addComment('TODO-1', 'Hello reviewer');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && data_get($r->data(), 'body.type') === 'doc'
        && data_get($r->data(), 'body.content.0.content.0.text') === 'Hello reviewer');
});

it('hyperlinks URLs in comment bodies with ADF link marks', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/comment' => Http::response(['ok' => true]),
    ]);

    makeJiraTracker()->addComment('TODO-1', 'PR opened: https://github.com/acme/api/pull/42');

    Http::assertSent(function (Request $r): bool {
        $nodes = data_get($r->data(), 'body.content.0.content', []);

        return count($nodes) === 2
            && $nodes[0]['text'] === 'PR opened: '
            && $nodes[1]['text'] === 'https://github.com/acme/api/pull/42'
            && data_get($nodes[1], 'marks.0.type') === 'link'
            && data_get($nodes[1], 'marks.0.attrs.href') === 'https://github.com/acme/api/pull/42';
    });
});

it('splits multi-line comment bodies into separate ADF paragraphs', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/comment' => Http::response(['ok' => true]),
    ]);

    makeJiraTracker()->addComment(
        'TODO-1',
        "PRs opened:\n- https://github.com/acme/api/pull/1\n- https://github.com/acme/web/pull/2",
    );

    Http::assertSent(function (Request $r): bool {
        $paragraphs = data_get($r->data(), 'body.content', []);
        if (count($paragraphs) !== 3) {
            return false;
        }
        // Each PR line must contain a node with a link mark on the URL.
        $linksHaveMarks = data_get($paragraphs[1], 'content.1.marks.0.type') === 'link'
            && data_get($paragraphs[2], 'content.1.marks.0.type') === 'link';

        return data_get($paragraphs[0], 'content.0.text') === 'PRs opened:'
            && $linksHaveMarks
            && data_get($paragraphs[1], 'content.1.attrs.href', null) === null // verifies attrs nest under marks
            && data_get($paragraphs[1], 'content.1.marks.0.attrs.href') === 'https://github.com/acme/api/pull/1';
    });
});

it('keeps trailing punctuation outside the link mark', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/comment' => Http::response(['ok' => true]),
    ]);

    makeJiraTracker()->addComment('TODO-1', 'See https://example.test/x. Thanks.');

    Http::assertSent(function (Request $r): bool {
        $nodes = data_get($r->data(), 'body.content.0.content', []);
        // Concatenate text across all nodes that don't have a link mark
        // so we don't have to depend on whether consecutive
        // plain-text nodes get merged or stay split.
        $plainAfterLink = '';
        foreach (array_slice($nodes, 2) as $n) {
            if (empty($n['marks'])) {
                $plainAfterLink .= $n['text'] ?? '';
            }
        }

        return $nodes[1]['text'] === 'https://example.test/x'
            && data_get($nodes[1], 'marks.0.attrs.href') === 'https://example.test/x'
            && $plainAfterLink === '. Thanks.';
    });
});

it('exposes its tracker name', function (): void {
    expect(makeJiraTracker()->name())->toBe('jira');
});

it('posts comments under the agent identity when configured', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/comment' => Http::response(['ok' => true]),
    ]);

    $tracker = makeJiraTracker([
        'backend' => ['email' => 'backend@example.com', 'token' => 'be-token', 'accountId' => 'acct-be'],
    ]);

    $tracker->addComment('TODO-1', 'work done', Role::Backend);

    Http::assertSent(function (Request $r): bool {
        $expected = 'Basic '.base64_encode('backend@example.com:be-token');

        return $r->method() === 'POST'
            && $r->hasHeader('Authorization', $expected);
    });
});

it('falls back to the service account when the role has no identity', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/comment' => Http::response(['ok' => true]),
    ]);

    makeJiraTracker()->addComment('TODO-1', 'work done', Role::Backend);

    Http::assertSent(function (Request $r): bool {
        $expected = 'Basic '.base64_encode('me@example.com:t');

        return $r->method() === 'POST'
            && $r->hasHeader('Authorization', $expected);
    });
});

it('assigns the issue using the service client when no author is given', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/assignee' => Http::response(['ok' => true]),
    ]);

    $tracker = makeJiraTracker([
        'qa' => ['email' => 'qa@example.com', 'token' => 'qa-token', 'accountId' => 'acct-qa'],
    ]);

    $tracker->assign('TODO-1', Role::Qa);

    Http::assertSent(function (Request $r): bool {
        $serviceAuth = 'Basic '.base64_encode('me@example.com:t');

        return $r->method() === 'PUT'
            && $r->hasHeader('Authorization', $serviceAuth)
            && $r->data() === ['accountId' => 'acct-qa'];
    });
});

it('routes the assignment through the author credentials when given', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/assignee' => Http::response(['ok' => true]),
    ]);

    $tracker = makeJiraTracker([
        'backend' => ['email' => 'be@example.com', 'token' => 'be-token', 'accountId' => 'acct-be'],
        'qa' => ['email' => 'qa@example.com', 'token' => 'qa-token', 'accountId' => 'acct-qa'],
    ]);

    $tracker->assign('TODO-1', Role::Qa, Role::Backend);

    Http::assertSent(function (Request $r): bool {
        $expected = 'Basic '.base64_encode('be@example.com:be-token');

        return $r->method() === 'PUT'
            && $r->hasHeader('Authorization', $expected)
            && $r->data() === ['accountId' => 'acct-qa'];
    });
});

it('skips assignment silently when neither role nor service has an accountId', function (): void {
    Http::fake();

    makeJiraTracker()->assign('TODO-1', Role::Qa);

    Http::assertNothingSent();
});

it('falls back to the service accountId when the role has none', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/issue/TODO-1/assignee' => Http::response(['ok' => true]),
    ]);

    $tracker = makeJiraTracker(identities: [], accountId: 'svc-acct');

    $tracker->assign('TODO-1', Role::Qa);

    Http::assertSent(function (Request $r): bool {
        return $r->method() === 'PUT'
            && $r->data() === ['accountId' => 'svc-acct'];
    });
});

it('listProjects returns key+name pairs and paginates until isLast', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/project/search?startAt=0*' => Http::response([
            'isLast' => false,
            'values' => [
                ['key' => 'AAA', 'name' => 'Alpha'],
                ['key' => 'BBB', 'name' => 'Beta'],
            ],
        ]),
        'example.atlassian.net/rest/api/3/project/search?startAt=2*' => Http::response([
            'isLast' => true,
            'values' => [
                ['key' => 'CCC', 'name' => 'Gamma'],
            ],
        ]),
    ]);

    $projects = makeJiraTracker()->listProjects();

    expect($projects)->toBe([
        ['key' => 'AAA', 'name' => 'Alpha'],
        ['key' => 'BBB', 'name' => 'Beta'],
        ['key' => 'CCC', 'name' => 'Gamma'],
    ]);
});

it('listProjects skips rows without a key and falls back to key when name is blank', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/project/search*' => Http::response([
            'isLast' => true,
            'values' => [
                ['key' => '', 'name' => 'Skip me'],
                ['key' => 'KEY', 'name' => ''],
            ],
        ]),
    ]);

    expect(makeJiraTracker()->listProjects())->toBe([
        ['key' => 'KEY', 'name' => 'KEY'],
    ]);
});

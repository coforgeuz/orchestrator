<?php

declare(strict_types=1);

use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Tasks\TaskItem;
use App\Tasks\Trackers\Jira\JiraTracker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function makeJiraTracker(): JiraTracker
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
    );
}

it('searches and maps Jira issues to TaskItem DTOs', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/search/jql*' => Http::response([
            'issues' => [[
                'key' => 'TODO-1',
                'fields' => [
                    'summary'  => 'Add filter',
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
    expect($items[0]->changeFingerprint)->toBe('2026-05-04T10:00:00.000+0000');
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

it('exposes its tracker name', function (): void {
    expect(makeJiraTracker()->name())->toBe('jira');
});

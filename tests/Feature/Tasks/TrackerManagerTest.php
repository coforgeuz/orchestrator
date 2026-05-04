<?php

declare(strict_types=1);

use App\Tasks\TrackerManager;
use App\Tasks\Trackers\ClickUp\ClickUpTracker;
use App\Tasks\Trackers\Jira\JiraTracker;
use App\Tasks\Trackers\Trello\TrelloTracker;

function makeManager(array $config = []): TrackerManager
{
    return new TrackerManager(container: app(), config: $config);
}

$jiraOptions = [
    'baseUrl' => 'https://x.atlassian.net',
    'email' => 'a@b.c',
    'token' => 't',
    'projectKey' => 'X',
    'jqlTemplate' => 'project = {project}',
    'fields' => ['summary'],
    'maxResults' => 10,
    'timeout' => 5,
];

it('returns the configured default when no name is given', function () use ($jiraOptions): void {
    $manager = makeManager([
        'default' => 'jira',
        'trackers' => ['jira' => ['driver' => JiraTracker::class, 'options' => $jiraOptions]],
    ]);

    expect($manager->get())->toBeInstanceOf(JiraTracker::class);
});

it('returns a named tracker', function () use ($jiraOptions): void {
    $manager = makeManager([
        'default' => 'jira',
        'trackers' => [
            'jira'    => ['driver' => JiraTracker::class, 'options' => $jiraOptions],
            'trello'  => ['driver' => TrelloTracker::class],
            'clickup' => ['driver' => ClickUpTracker::class],
        ],
    ]);

    expect($manager->get('trello'))->toBeInstanceOf(TrelloTracker::class);
    expect($manager->get('clickup'))->toBeInstanceOf(ClickUpTracker::class);
});

it('lists all available tracker names', function () use ($jiraOptions): void {
    $manager = makeManager([
        'default' => 'jira',
        'trackers' => [
            'jira'    => ['driver' => JiraTracker::class, 'options' => $jiraOptions],
            'trello'  => ['driver' => TrelloTracker::class],
            'clickup' => ['driver' => ClickUpTracker::class],
        ],
    ]);

    expect($manager->available())->toBe(['jira', 'trello', 'clickup']);
});

it('throws when no default tracker is configured', function (): void {
    makeManager(['trackers' => []])->get();
})->throws(RuntimeException::class, 'No default tracker');

it('throws on an unknown tracker name', function (): void {
    makeManager(['default' => 'jira', 'trackers' => []])->get('ghost');
})->throws(RuntimeException::class, "Unknown tracker 'ghost'");

it('throws when a tracker entry has an invalid driver class', function (): void {
    makeManager([
        'default' => 'broken',
        'trackers' => ['broken' => ['driver' => stdClass::class]],
    ])->get();
})->throws(RuntimeException::class, "invalid driver");

<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\TrackerConfig;
use App\Tasks\TrackerManager;
use App\Tasks\Trackers\Jira\JiraTracker;

it('builds a JiraTracker for a project bound to a jira tracker config', function (): void {
    $tracker = TrackerConfig::create([
        'name' => 'jira-main',
        'type' => 'jira',
        'base_url' => 'https://x.atlassian.net',
        'email' => 'a@b.c',
        'api_token' => 't',
        'account_id' => 'acc',
        'enabled' => true,
    ]);
    $project = Project::create([
        'name' => 'p',
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'X',
        'enabled' => true,
    ]);

    expect((new TrackerManager(app()))->for($project))->toBeInstanceOf(JiraTracker::class);
});

it('throws when the project has no tracker config', function (): void {
    $project = new Project(['name' => 'p', 'tracker_project_key' => 'X']);
    (new TrackerManager(app()))->for($project);
})->throws(RuntimeException::class, 'no tracker config');

it('throws when the tracker is disabled', function (): void {
    $tracker = TrackerConfig::create(['name' => 'jira-main', 'type' => 'jira', 'enabled' => false]);
    $project = Project::create([
        'name' => 'p',
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'X',
    ]);
    (new TrackerManager(app()))->for($project);
})->throws(RuntimeException::class, 'is disabled');

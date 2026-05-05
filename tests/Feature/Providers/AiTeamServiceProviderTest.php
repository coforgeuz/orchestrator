<?php

declare(strict_types=1);

use App\AI\ProviderResolver;
use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Support\ProjectResolver;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TrackerManager;
use App\Tasks\Trackers\Jira\JiraTracker;

it('binds AdfFlattener and JqlBuilder as singletons', function (): void {
    expect(app(AdfFlattener::class))->toBe(app(AdfFlattener::class));
    expect(app(JqlBuilder::class))->toBe(app(JqlBuilder::class));
});

it('resolves ProjectResolver from config/projects.php', function (): void {
    config()->set('projects.default_path', sys_get_temp_dir());
    config()->set('projects.paths', []);

    $resolver = app(ProjectResolver::class);

    expect($resolver)->toBeInstanceOf(ProjectResolver::class);
    expect($resolver->resolve('ANY'))->toBe(sys_get_temp_dir());
});

it('resolves the TrackerRegistry as a TrackerManager backed by config', function (): void {
    config()->set('trackers.default', 'jira');
    config()->set('trackers.trackers.jira', [
        'driver'  => JiraTracker::class,
        'options' => [
            'baseUrl'     => 'https://x.atlassian.net',
            'email'       => 'a@b.c',
            'token'       => 't',
            'projectKey'  => 'X',
            'jqlTemplate' => 'project = {project}',
            'fields'      => ['summary'],
            'maxResults'  => 10,
            'timeout'     => 5,
        ],
    ]);

    $registry = app(TrackerRegistry::class);

    expect($registry)->toBeInstanceOf(TrackerManager::class);
    expect($registry->get('jira'))->toBeInstanceOf(JiraTracker::class);
});

it('resolves the AI ProviderResolver wired with config/ai.php', function (): void {
    config()->set('ai.default', 'claude-cli');
    config()->set('ai.drivers', [
        'claude-cli' => ['transport' => 'cli', 'binary' => 'claude'],
    ]);

    $resolver = app(ProviderResolver::class);

    expect($resolver)->toBeInstanceOf(ProviderResolver::class);
    expect($resolver->resolve()->name())->toBe('claude-cli');
});

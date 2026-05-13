<?php

declare(strict_types=1);

use App\Models\TrackerConfig;
use App\Models\User;
use Illuminate\Support\Facades\Http;

function makeAdminForTrackerEndpoint(): User
{
    return User::create([
        'name' => 'Admin',
        'email' => 'tracker-admin@example.test',
        'password' => 'secret',
    ]);
}

it('returns the list of projects from the configured Jira tracker', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/project/search*' => Http::response([
            'isLast' => true,
            'values' => [
                ['key' => 'AAA', 'name' => 'Alpha'],
                ['key' => 'BBB', 'name' => 'Beta'],
            ],
        ]),
    ]);

    $tracker = TrackerConfig::create([
        'name' => 'jira-1',
        'type' => 'jira',
        'base_url' => 'https://example.atlassian.net',
        'email' => 'svc@example.com',
        'api_token' => 'svc-token',
        'enabled' => true,
    ]);

    $this->actingAs(makeAdminForTrackerEndpoint())
        ->getJson(route('admin.trackers.projects', $tracker))
        ->assertOk()
        ->assertExactJson([
            'projects' => [
                ['key' => 'AAA', 'name' => 'Alpha'],
                ['key' => 'BBB', 'name' => 'Beta'],
            ],
        ]);
});

it('refuses to list projects for a disabled tracker', function (): void {
    $tracker = TrackerConfig::create([
        'name' => 'jira-disabled',
        'type' => 'jira',
        'base_url' => 'https://example.atlassian.net',
        'email' => 'svc@example.com',
        'api_token' => 'svc-token',
        'enabled' => false,
    ]);

    $this->actingAs(makeAdminForTrackerEndpoint())
        ->getJson(route('admin.trackers.projects', $tracker))
        ->assertStatus(422)
        ->assertJsonPath('projects', []);
});

it('surfaces the HTTP status and response when the tracker call fails', function (): void {
    Http::fake([
        'example.atlassian.net/rest/api/3/project/search*' => Http::response(
            ['errorMessages' => ['nope']],
            401,
        ),
    ]);

    $tracker = TrackerConfig::create([
        'name' => 'jira-broken',
        'type' => 'jira',
        'base_url' => 'https://example.atlassian.net',
        'email' => 'svc@example.com',
        'api_token' => 'bad-token',
        'enabled' => true,
    ]);

    $this->actingAs(makeAdminForTrackerEndpoint())
        ->getJson(route('admin.trackers.projects', $tracker))
        ->assertStatus(502)
        ->assertJsonPath('http_status', 401);
});

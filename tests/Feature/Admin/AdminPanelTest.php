<?php

declare(strict_types=1);

use App\Models\Agent;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\TrackerConfig;
use App\Models\User;

function makeAdmin(): User
{
    return User::create([
        'name' => 'Admin',
        'email' => 'admin@example.test',
        'password' => 'secret',
    ]);
}

it('redirects guests from /admin to /login', function (): void {
    $this->get('/admin')->assertRedirect('/login');
});

it('logs a user in with valid credentials', function (): void {
    $admin = makeAdmin();

    $this->post('/login', [
        'email' => $admin->email,
        'password' => 'secret',
    ])->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($admin);
});

it('rejects invalid credentials', function (): void {
    makeAdmin();

    $this->post('/login', ['email' => 'admin@example.test', 'password' => 'wrong'])
        ->assertRedirect()
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('renders the admin dashboard for an authenticated user', function (): void {
    $this->actingAs(makeAdmin())
        ->get('/admin')
        ->assertOk()
        ->assertSee('Dashboard');
});

it('can create a tracker config via the admin form', function (): void {
    $this->actingAs(makeAdmin());

    $this->post(route('admin.trackers.store'), [
        'name' => 'jira-main',
        'type' => 'jira',
        'base_url' => 'https://acme.atlassian.net/',
        'email' => 'svc@acme.com',
        'api_token' => 'tok',
        'account_id' => 'acc',
        'enabled' => '1',
        'options' => '',
    ])->assertRedirect(route('admin.trackers.index'));

    $row = TrackerConfig::where('name', 'jira-main')->first();
    expect($row)->not->toBeNull();
    expect($row->base_url)->toBe('https://acme.atlassian.net');
    expect($row->api_token)->toBe('tok');
});

it('attaches a path to a project via the admin form', function (): void {
    $this->actingAs(makeAdmin());
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);

    $this->post(route('admin.projects.paths.store', $project), [
        'path' => sys_get_temp_dir(),
        'is_default' => '1',
    ])->assertRedirect();

    expect($project->paths()->count())->toBe(1);
    expect($project->paths()->where('is_default', true)->exists())->toBeTrue();
});

it('seeds the bundled default agents in one click', function (): void {
    $this->actingAs(makeAdmin());
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    AiDriver::create(['name' => 'd', 'transport' => 'cli', 'binary' => 'echo', 'is_default' => true, 'enabled' => true]);

    $this->post(route('admin.projects.agents.seed-defaults', $project))->assertRedirect();

    expect(Agent::count())->toBe(5);
    expect(Agent::pluck('role')->sort()->values()->all())
        ->toBe(['backend', 'frontend', 'pm', 'qa', 'security']);
    expect(Agent::where('role', 'pm')->value('skill'))->toContain('Manager');
});

it('does not duplicate when seeding defaults twice', function (): void {
    $this->actingAs(makeAdmin());
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    AiDriver::create(['name' => 'd', 'transport' => 'cli', 'binary' => 'echo', 'is_default' => true, 'enabled' => true]);

    $this->post(route('admin.projects.agents.seed-defaults', $project));
    $this->post(route('admin.projects.agents.seed-defaults', $project));

    expect(Agent::count())->toBe(5);
});

it('attaches an agent to a project via the admin form', function (): void {
    $this->actingAs(makeAdmin());
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    $driver = AiDriver::create(['name' => 'd', 'transport' => 'cli', 'binary' => 'echo']);
    $agent = Agent::create([
        'name' => 'be', 'role' => 'backend', 'skill' => 'do work',
        'driver_id' => $driver->id, 'enabled' => true,
    ]);

    $this->post(route('admin.projects.agents.attach', $project), ['agent_id' => $agent->id])
        ->assertRedirect();

    expect($project->agents()->count())->toBe(1);
});

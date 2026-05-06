<?php

declare(strict_types=1);

use App\AI\Contracts\LlmDriver;
use App\AI\Contracts\ProviderRegistry;
use App\Agents\Agent;
use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Agents\Roles\CyberSecurityEngineerAgent;
use App\Agents\Roles\ProjectManagerAgent;
use App\Models\Agent as AgentModel;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\TrackerConfig;
use Tests\Support\FakeLlmDriver;

function makeFakeRegistry(): ProviderRegistry
{
    return new class implements ProviderRegistry {
        public function resolve(?string $driverName = null): LlmDriver
        {
            return new FakeLlmDriver(responses: ['x'], name: 'fake');
        }
    };
}

function makeProjectWithAgent(string $role, ?string $classOverride = null): Project
{
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    $driver = AiDriver::create(['name' => 'd', 'transport' => 'cli', 'binary' => '/bin/echo', 'enabled' => true]);
    $agent = AgentModel::create([
        'name' => "agent-{$role}",
        'role' => $role,
        'skill' => 'system prompt',
        'class_override' => $classOverride,
        'driver_id' => $driver->id,
        'enabled' => true,
    ]);
    $project->agents()->attach($agent->id);
    return $project;
}

it('builds a base Agent for a role assigned to the project', function (): void {
    $project = makeProjectWithAgent('backend');
    $agent = (new AgentFactory(makeFakeRegistry()))->make($project, 'backend');

    expect($agent)->toBeInstanceOf(Agent::class);
    expect($agent->role())->toBe(Role::Backend);
});

it('uses the agent class_override when set', function (): void {
    $project = makeProjectWithAgent('pm', ProjectManagerAgent::class);
    expect((new AgentFactory(makeFakeRegistry()))->make($project, Role::ProjectManager))
        ->toBeInstanceOf(ProjectManagerAgent::class);
});

it('throws when no agent is assigned for that role', function (): void {
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    (new AgentFactory(makeFakeRegistry()))->make($project, Role::Backend);
})->throws(RuntimeException::class, 'no enabled agent for role');

it('throws when role string is unknown', function (): void {
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);
    $project = Project::create(['name' => 'p', 'tracker_config_id' => $tracker->id, 'tracker_project_key' => 'X']);
    (new AgentFactory(makeFakeRegistry()))->make($project, 'ghost');
})->throws(RuntimeException::class, "Unknown agent role 'ghost'");

it('falls back to the role default class when class_override is blank (pm)', function (): void {
    $project = makeProjectWithAgent('pm');
    expect((new AgentFactory(makeFakeRegistry()))->make($project, Role::ProjectManager))
        ->toBeInstanceOf(ProjectManagerAgent::class);
});

it('falls back to the role default class when class_override is blank (security)', function (): void {
    $project = makeProjectWithAgent('security');
    expect((new AgentFactory(makeFakeRegistry()))->make($project, Role::Security))
        ->toBeInstanceOf(CyberSecurityEngineerAgent::class);
});

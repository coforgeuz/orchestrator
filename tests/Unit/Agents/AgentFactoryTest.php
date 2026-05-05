<?php

declare(strict_types=1);

use App\Agents\Agent;
use App\Agents\AgentFactory;
use App\Agents\Role;
use App\Agents\Roles\ProjectManagerAgent;
use App\AI\ProviderResolver;

beforeEach(function (): void {
    $this->resolver = new ProviderResolver([
        'default' => 'fake-cli',
        'drivers' => [
            'fake-cli' => ['transport' => 'cli', 'binary' => '/bin/echo'],
            'other'    => ['transport' => 'cli', 'binary' => '/bin/echo'],
        ],
    ]);
});

it('builds a base Agent for a role with no class override (string lookup)', function (): void {
    $factory = new AgentFactory($this->resolver, [
        'roles' => [Role::Backend->value => ['system' => 'be system']],
    ]);

    $agent = $factory->make('backend');

    expect($agent)->toBeInstanceOf(Agent::class);
    expect($agent->role())->toBe(Role::Backend);
    expect($agent->driverName())->toBe('fake-cli');
});

it('accepts a Role enum directly', function (): void {
    $factory = new AgentFactory($this->resolver, [
        'roles' => [Role::Qa->value => ['system' => 'qa system']],
    ]);

    expect($factory->make(Role::Qa)->role())->toBe(Role::Qa);
});

it('instantiates the configured class when one is set', function (): void {
    $factory = new AgentFactory($this->resolver, [
        'roles' => [
            Role::ProjectManager->value => [
                'class'  => ProjectManagerAgent::class,
                'system' => 'plan',
            ],
        ],
    ]);

    expect($factory->make(Role::ProjectManager))->toBeInstanceOf(ProjectManagerAgent::class);
});

it('uses the per-role driver override when set', function (): void {
    $factory = new AgentFactory($this->resolver, [
        'roles' => [Role::Qa->value => ['system' => 'qa', 'driver' => 'other']],
    ]);

    expect($factory->make(Role::Qa)->driverName())->toBe('other');
});

it('throws when the requested role is not a known enum case', function (): void {
    $factory = new AgentFactory($this->resolver, ['roles' => []]);

    $factory->make('ghost');
})->throws(RuntimeException::class, "Unknown agent role 'ghost'");

it('throws when the role config is missing a system prompt', function (): void {
    $factory = new AgentFactory($this->resolver, [
        'roles' => [Role::Backend->value => ['driver' => null]],
    ]);

    $factory->make(Role::Backend);
})->throws(RuntimeException::class, 'system prompt');

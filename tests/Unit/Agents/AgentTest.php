<?php

declare(strict_types=1);

use App\Agents\Agent;
use App\Agents\Role;
use Tests\Support\FakeLlmDriver;

it('forwards system, user, and cwd to the driver', function (): void {
    $driver = new FakeLlmDriver(responses: ['ok'], name: 'fake-1');
    $agent = new Agent(role: Role::Backend, systemPrompt: 'SYS', driver: $driver);

    $output = $agent->execute('USER', '/tmp');

    expect($output)->toBe('ok');
    expect($driver->lastCall())->toMatchArray([
        'system' => 'SYS',
        'user'   => 'USER',
        'cwd'    => '/tmp',
    ]);
});

it('exposes its role enum and driver name', function (): void {
    $driver = new FakeLlmDriver(name: 'echo');
    $agent = new Agent(role: Role::Qa, systemPrompt: 's', driver: $driver);

    expect($agent->role())->toBe(Role::Qa);
    expect($agent->driverName())->toBe('echo');
});

it('passes a null cwd when none is provided', function (): void {
    $driver = new FakeLlmDriver(responses: ['x']);
    $agent = new Agent(role: Role::Backend, systemPrompt: 's', driver: $driver);

    $agent->execute('u');

    expect($driver->lastCall()['cwd'])->toBeNull();
});

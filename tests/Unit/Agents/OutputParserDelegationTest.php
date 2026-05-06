<?php

declare(strict_types=1);

use App\Agents\Outputs\OutputParser;
use App\Agents\Role;

it('parses needs_delegation for a worker role', function (): void {
    $json = json_encode([
        'action' => 'needs_delegation',
        'target_role' => 'frontend',
        'question' => 'Need a /thumbnail endpoint that…',
    ]);

    $out = (new OutputParser())->parse(Role::Backend, $json);

    expect($out->needsDelegation)->toBeTrue();
    expect($out->delegationTarget)->toBe(Role::Frontend);
    expect($out->question)->toBe('Need a /thumbnail endpoint that…');
});

it('rejects delegating to self', function (): void {
    $json = json_encode([
        'action' => 'needs_delegation',
        'target_role' => 'backend',
        'question' => 'help',
    ]);

    (new OutputParser())->parse(Role::Backend, $json);
})->throws(InvalidArgumentException::class, 'cannot delegate to itself');

it('rejects delegating to PM', function (): void {
    $json = json_encode([
        'action' => 'needs_delegation',
        'target_role' => 'pm',
        'question' => 'help',
    ]);

    (new OutputParser())->parse(Role::Backend, $json);
})->throws(InvalidArgumentException::class, 'target_role must be one of');

it('rejects unknown target_role', function (): void {
    $json = json_encode([
        'action' => 'needs_delegation',
        'target_role' => 'devops',
        'question' => 'help',
    ]);

    (new OutputParser())->parse(Role::Backend, $json);
})->throws(InvalidArgumentException::class, 'target_role must be one of');

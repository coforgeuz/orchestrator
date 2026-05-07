<?php

declare(strict_types=1);

use App\Agents\Role;
use App\Agents\SystemPromptWrapper;

it('wraps user skill with framework protocol for every role', function (Role $role): void {
    $wrapped = (new SystemPromptWrapper())->wrap($role, 'do the thing');

    expect($wrapped)
        ->toContain('FRAMEWORK PROTOCOL')
        ->toContain('## Domain Skill')
        ->toContain('do the thing')
        ->toContain('FRAMEWORK FINAL REMINDER');
})->with([
    Role::ProjectManager,
    Role::Backend,
    Role::Frontend,
    Role::Qa,
    Role::Security,
]);

it('lists the worker actions in the final reminder for engineers', function (): void {
    $wrapped = (new SystemPromptWrapper())->wrap(Role::Backend, 'x');

    expect($wrapped)->toContain('complete | needs_clarification | needs_delegation | needs_wait');
});

it('lists only plan/clarification actions for the PM', function (): void {
    $wrapped = (new SystemPromptWrapper())->wrap(Role::ProjectManager, 'x');

    expect($wrapped)
        ->toContain('plan | needs_clarification')
        ->not->toContain('needs_delegation')
        ->not->toContain('needs_wait');
});

it('handles an empty user skill gracefully', function (): void {
    $wrapped = (new SystemPromptWrapper())->wrap(Role::Qa, '');

    expect($wrapped)->toContain('no domain skill configured');
});

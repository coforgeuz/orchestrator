<?php

declare(strict_types=1);

use App\Agents\PlanItem;
use App\Agents\Role;

it('hydrates from an associative array with all fields', function (): void {
    $item = PlanItem::fromArray([
        'id'          => 'be-1',
        'role'        => 'backend',
        'title'       => 'Add status filter',
        'description' => 'Add ?status=open query param to /tasks endpoint',
        'depends_on'  => ['be-0'],
    ]);

    expect($item->id)->toBe('be-1');
    expect($item->role)->toBe(Role::Backend);
    expect($item->title)->toBe('Add status filter');
    expect($item->description)->toBe('Add ?status=open query param to /tasks endpoint');
    expect($item->dependsOn)->toBe(['be-0']);
});

it('defaults depends_on to an empty list when missing', function (): void {
    $item = PlanItem::fromArray([
        'id'          => 'qa-1',
        'role'        => 'qa',
        'title'       => 'Validate',
        'description' => 'Run the suite',
    ]);

    expect($item->dependsOn)->toBe([]);
});

it('throws when a required field is missing', function (): void {
    PlanItem::fromArray(['id' => 'x']);
})->throws(InvalidArgumentException::class, 'role');

it('throws when role is not one of the allowed values', function (): void {
    PlanItem::fromArray([
        'id'          => 'x-1',
        'role'        => 'devops',
        'title'       => 'do',
        'description' => 'thing',
    ]);
})->throws(InvalidArgumentException::class, 'role');

it('throws when depends_on is not a list of strings', function (): void {
    PlanItem::fromArray([
        'id'          => 'x-1',
        'role'        => 'backend',
        'title'       => 'do',
        'description' => 'thing',
        'depends_on'  => 'be-0',
    ]);
})->throws(InvalidArgumentException::class, 'depends_on');

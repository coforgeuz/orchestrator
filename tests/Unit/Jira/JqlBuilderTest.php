<?php

declare(strict_types=1);

use App\Jira\JqlBuilder;

beforeEach(function (): void {
    $this->builder = new JqlBuilder;
});

it('replaces a single token in a template', function (): void {
    $result = $this->builder->build(
        'project = {project} AND status = "To Do"',
        ['project' => 'TODO'],
    );

    expect($result)->toBe('project = TODO AND status = "To Do"');
});

it('replaces multiple tokens', function (): void {
    $result = $this->builder->build(
        'project = {project} AND assignee = {user}',
        ['project' => 'API', 'user' => 'currentUser()'],
    );

    expect($result)->toBe('project = API AND assignee = currentUser()');
});

it('returns the template unchanged when no tokens are provided', function (): void {
    $result = $this->builder->build('status = "To Do"', []);

    expect($result)->toBe('status = "To Do"');
});

it('leaves unknown tokens in place', function (): void {
    $result = $this->builder->build(
        'project = {project} AND assignee = {user}',
        ['project' => 'X'],
    );

    expect($result)->toBe('project = X AND assignee = {user}');
});

<?php

declare(strict_types=1);

use App\GitHub\BranchNamer;

beforeEach(function (): void {
    $this->namer = new BranchNamer;
});

it('slugifies the issue key and a short summary', function (): void {
    expect($this->namer->name('TODO-42', 'Add status filter'))
        ->toBe('todo-42-add-status-filter');
});

it('truncates very long summaries', function (): void {
    $long = 'this is a really long summary that nobody wants to read in a branch name and goes on';
    $result = $this->namer->name('PROJ-1', $long);

    expect(strlen($result))->toBeLessThanOrEqual(60);
    expect($result)->toStartWith('proj-1-');
});

it('falls back to the issue key when summary is empty', function (): void {
    expect($this->namer->name('PROJ-9', ''))->toBe('proj-9');
});

it('strips characters that are illegal in git branch names', function (): void {
    expect($this->namer->name('TODO-1', 'Fix: bug @ login!'))
        ->toBe('todo-1-fix-bug-login');
});

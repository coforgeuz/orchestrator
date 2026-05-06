<?php

declare(strict_types=1);

use App\GitHub\BranchNamer;
use App\GitHub\GitHubService;
use Tests\Support\FakeCommandRunner;

function makeService(FakeCommandRunner $runner): GitHubService
{
    return new GitHubService($runner, new BranchNamer);
}

it('returns null when there is nothing to commit', function (): void {
    $runner = (new FakeCommandRunner)
        ->queue('git status', stdout: ''); // empty porcelain output = clean tree

    $result = makeService($runner)->openPullRequest('/tmp', 'TODO-1', 'title', 'body');

    expect($result)->toBeNull();
    expect($runner->commands())->toContain(['git', 'status', '--porcelain']);
});

it('creates branch, commits, pushes, opens PR, returns URL on happy path', function (): void {
    $runner = (new FakeCommandRunner)
        ->queue('git status', stdout: ' M src/foo.ts')
        ->queue('git rev-parse', exitCode: 1) // branch does not yet exist
        ->queue('git checkout', stdout: '')
        ->queue('git add', stdout: '')
        ->queue('git diff', exitCode: 1) // something is staged
        ->queue('git commit', stdout: '')
        ->queue('git push', stdout: '')
        ->queue('gh pr', stdout: 'https://github.com/o/r/pull/42');

    $url = makeService($runner)->openPullRequest(
        workingDir: '/tmp',
        issueKey: 'TODO-1',
        title: 'TODO-1: Add filter',
        body: 'see Jira',
    );

    expect($url)->toBe('https://github.com/o/r/pull/42');

    $cmds = $runner->commands();
    expect($cmds)->toContain(['git', 'status', '--porcelain']);
    $checkout = collect($cmds)->first(fn (array $c): bool => ($c[0] ?? null) === 'git' && ($c[1] ?? null) === 'checkout');
    expect($checkout)->not->toBeNull();
    expect($checkout[2])->toBe('-b');
    expect($checkout[3])->toBe('todo-1-todo-1-add-filter'); // branch name from key + title
});

it('reuses an existing branch and skips the commit when nothing is staged', function (): void {
    $runner = (new FakeCommandRunner)
        ->queue('git status', stdout: ' M src/foo.ts')
        ->queue('git rev-parse', exitCode: 0) // branch already exists
        ->queue('git checkout', stdout: '')
        ->queue('git add', stdout: '')
        ->queue('git diff', exitCode: 0) // nothing staged
        ->queue('git push', stdout: '')
        ->queue('gh pr', stdout: 'https://github.com/o/r/pull/7');

    $url = makeService($runner)->openPullRequest('/tmp', 'TODO-1', 'TODO-1: Add filter', '');

    expect($url)->toBe('https://github.com/o/r/pull/7');

    $cmds = $runner->commands();
    expect(collect($cmds)->contains(fn (array $c): bool => ($c[0] ?? null) === 'git' && ($c[1] ?? null) === 'commit'))
        ->toBeFalse();
    $checkout = collect($cmds)->first(fn (array $c): bool => ($c[0] ?? null) === 'git' && ($c[1] ?? null) === 'checkout');
    expect($checkout[2])->toBe('todo-1-todo-1-add-filter'); // no -b, plain switch
});

it('passes the working directory to every command', function (): void {
    $runner = (new FakeCommandRunner)
        ->queue('git status', stdout: ' M x')
        ->queue('gh pr', stdout: 'https://x/y/pull/1');

    makeService($runner)->openPullRequest('/repo', 'P-1', 'do', '');

    foreach ($runner->calls as $call) {
        expect($call['cwd'])->toBe('/repo');
    }
});

it('throws when gh pr create returns non-zero', function (): void {
    $runner = (new FakeCommandRunner)
        ->queue('git status', stdout: ' M x')
        ->queue('gh pr', exitCode: 1, stderr: 'no auth');

    makeService($runner)->openPullRequest('/tmp', 'P-1', 'do', '');
})->throws(RuntimeException::class, 'gh pr create');

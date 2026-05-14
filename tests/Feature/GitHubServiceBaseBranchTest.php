<?php

declare(strict_types=1);

use App\GitHub\BranchNamer;
use App\GitHub\Contracts\CommandRunner;
use App\GitHub\GitHubService;

/**
 * Records every invocation and routes responses with a callable so we can
 * disambiguate `gh pr view` (must fail so the service proceeds) from
 * `gh pr create` (returns the PR URL). The shared FakeCommandRunner keys
 * responses by argv[0..1] only, which can't distinguish the two.
 */
final class BaseBranchCommandRunner implements CommandRunner
{
    /** @var list<list<string>> */
    public array $commands = [];

    public function __construct(
        /** @var callable(list<string>): array{exitCode:int,stdout:string,stderr:string} */
        private $responder,
    ) {}

    public function run(array $command, ?string $cwd = null, ?int $timeout = null): array
    {
        $this->commands[] = $command;

        return ($this->responder)($command);
    }
}

function happyPathResponder(string $createStdout = 'https://github.com/o/r/pull/1'): callable
{
    return function (array $cmd) use ($createStdout): array {
        $a = $cmd[0] ?? '';
        $b = $cmd[1] ?? '';
        $c = $cmd[2] ?? '';

        if ($a === 'git' && $b === 'status') {
            return ['exitCode' => 0, 'stdout' => ' M src/foo.ts', 'stderr' => ''];
        }
        if ($a === 'git' && $b === 'rev-parse') {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => '']; // branch doesn't exist
        }
        if ($a === 'git' && $b === 'diff') {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => '']; // something staged
        }
        if ($a === 'gh' && $b === 'pr' && $c === 'view') {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'no pr']; // force create
        }
        if ($a === 'gh' && $b === 'pr' && $c === 'create') {
            return ['exitCode' => 0, 'stdout' => $createStdout, 'stderr' => ''];
        }

        return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
    };
}

function findCreateCommand(BaseBranchCommandRunner $runner): ?array
{
    foreach ($runner->commands as $cmd) {
        if (($cmd[0] ?? null) === 'gh' && ($cmd[1] ?? null) === 'pr' && ($cmd[2] ?? null) === 'create') {
            return $cmd;
        }
    }

    return null;
}

it('appends --base <branch> to gh pr create when a base branch is provided', function (): void {
    $runner = new BaseBranchCommandRunner(happyPathResponder('https://github.com/o/r/pull/9'));
    $service = new GitHubService($runner, new BranchNamer);

    $url = $service->openPullRequest(
        workingDir: '/tmp',
        issueKey: 'TODO-2',
        title: 'TODO-2: Ship it',
        body: 'see Jira',
        baseBranch: 'develop',
    );

    expect($url)->toBe('https://github.com/o/r/pull/9');

    $create = findCreateCommand($runner);
    expect($create)->not->toBeNull();
    expect($create)->toContain('--base');
    expect($create)->toContain('develop');

    $baseIdx = array_search('--base', $create, true);
    expect($create[$baseIdx + 1] ?? null)->toBe('develop');
});

it('omits --base from gh pr create when no base branch is provided', function (): void {
    $runner = new BaseBranchCommandRunner(happyPathResponder());
    $service = new GitHubService($runner, new BranchNamer);

    $service->openPullRequest(
        workingDir: '/tmp',
        issueKey: 'TODO-3',
        title: 'TODO-3: Default base',
        body: '',
    );

    $create = findCreateCommand($runner);
    expect($create)->not->toBeNull();
    expect(in_array('--base', $create, true))->toBeFalse();
});

it('omits --base when base branch is the empty string', function (): void {
    $runner = new BaseBranchCommandRunner(happyPathResponder());
    $service = new GitHubService($runner, new BranchNamer);

    $service->openPullRequest(
        workingDir: '/tmp',
        issueKey: 'TODO-4',
        title: 'TODO-4: empty base',
        body: '',
        baseBranch: '',
    );

    $create = findCreateCommand($runner);
    expect($create)->not->toBeNull();
    expect(in_array('--base', $create, true))->toBeFalse();
});

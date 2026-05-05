<?php

declare(strict_types=1);

namespace Tests\Support;

use App\GitHub\Contracts\CommandRunner;

/**
 * Test double for CommandRunner. Records every invocation and returns
 * canned responses keyed by the first two argv tokens (e.g. "git status",
 * "gh pr"). Falls back to a default success when no match is queued.
 */
final class FakeCommandRunner implements CommandRunner
{
    /** @var list<array{cmd: list<string>, cwd: ?string}> */
    public array $calls = [];

    /** @var array<string, array{exitCode: int, stdout: string, stderr: string}> */
    private array $responses = [];

    public function queue(string $signature, int $exitCode = 0, string $stdout = '', string $stderr = ''): self
    {
        $this->responses[$signature] = compact('exitCode', 'stdout', 'stderr');
        return $this;
    }

    public function run(array $command, ?string $cwd = null, ?int $timeout = null): array
    {
        $this->calls[] = ['cmd' => $command, 'cwd' => $cwd];

        $signature = ($command[0] ?? '') . ' ' . ($command[1] ?? '');

        return $this->responses[$signature] ?? ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
    }

    public function commands(): array
    {
        return array_map(static fn (array $c): array => $c['cmd'], $this->calls);
    }
}

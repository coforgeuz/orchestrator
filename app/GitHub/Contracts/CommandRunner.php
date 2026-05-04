<?php

declare(strict_types=1);

namespace App\GitHub\Contracts;

/**
 * Narrow port over subprocess execution. The GitHub layer depends on this
 * (not directly on Symfony Process), so tests can substitute a fake that
 * records commands and returns canned output.
 */
interface CommandRunner
{
    /**
     * @param  list<string>  $command
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function run(array $command, ?string $cwd = null, ?int $timeout = null): array;
}

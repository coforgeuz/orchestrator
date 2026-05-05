<?php

declare(strict_types=1);

namespace App\GitHub;

use App\GitHub\Contracts\CommandRunner;
use Symfony\Component\Process\Process;

/**
 * Production CommandRunner backed by Symfony Process. No business logic
 * lives here — just a thin adapter from our contract to Process.
 */
final class ProcessCommandRunner implements CommandRunner
{
    public function run(array $command, ?string $cwd = null, ?int $timeout = null): array
    {
        $process = new Process(command: $command, cwd: $cwd, timeout: $timeout ?? 120);
        $process->run();

        return [
            'exitCode' => $process->getExitCode() ?? -1,
            'stdout'   => trim($process->getOutput()),
            'stderr'   => trim($process->getErrorOutput()),
        ];
    }
}

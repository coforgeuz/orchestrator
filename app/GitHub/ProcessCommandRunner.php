<?php

declare(strict_types=1);

namespace App\GitHub;

use App\GitHub\Contracts\CommandRunner;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Production CommandRunner backed by Symfony Process. No business logic
 * lives here — just a thin adapter from our contract to Process.
 *
 * Web/queue PHP processes typically have a stripped-down PATH that omits
 * `/opt/homebrew/bin`, `~/.local/bin`, etc. We resolve the leading
 * executable through ExecutableFinder against an explicit set of common
 * install dirs so `git`/`gh` work even when the parent PATH is bare.
 */
final class ProcessCommandRunner implements CommandRunner
{
    /** @var array<string,string> */
    private static array $resolved = [];

    public function run(array $command, ?string $cwd = null, ?int $timeout = null): array
    {
        if ($command !== [] && is_string($command[0]) && ! str_starts_with($command[0], '/')) {
            $command[0] = $this->resolve($command[0]);
        }

        $process = new Process(
            command: $command,
            cwd: $cwd,
            env: ['PATH' => $this->augmentedPath()],
            timeout: $timeout ?? 120,
        );
        $process->run();

        return [
            'exitCode' => $process->getExitCode() ?? -1,
            'stdout'   => trim($process->getOutput()),
            'stderr'   => trim($process->getErrorOutput()),
        ];
    }

    private function resolve(string $name): string
    {
        if (isset(self::$resolved[$name])) {
            return self::$resolved[$name];
        }

        $found = (new ExecutableFinder())->find($name, null, $this->extraDirs());

        return self::$resolved[$name] = $found ?: $name;
    }

    /** @return list<string> */
    private function extraDirs(): array
    {
        $home = (string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? ''));

        return array_values(array_filter([
            $home !== '' ? $home . '/.local/bin' : null,
            '/opt/homebrew/bin',
            '/usr/local/bin',
            '/usr/bin',
            '/bin',
        ]));
    }

    private function augmentedPath(): string
    {
        $current = (string) (getenv('PATH') ?: ($_SERVER['PATH'] ?? ''));
        $parts = $current === '' ? [] : explode(PATH_SEPARATOR, $current);

        foreach ($this->extraDirs() as $dir) {
            if (! in_array($dir, $parts, true) && is_dir($dir)) {
                $parts[] = $dir;
            }
        }

        return implode(PATH_SEPARATOR, $parts);
    }
}

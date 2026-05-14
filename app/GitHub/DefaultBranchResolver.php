<?php

declare(strict_types=1);

namespace App\GitHub;

use App\GitHub\Contracts\CommandRunner;

/**
 * Reads the default branch a working directory's `origin` remote points
 * at. Used by the project form to show operators what `gh pr create`
 * would target when no per-path override is set.
 *
 * Best-effort and side-effect free: a path that doesn't exist, isn't a
 * git repo, or has no `origin/HEAD` resolves to null and the UI falls
 * back to the generic "repo default" hint.
 */
final class DefaultBranchResolver
{
    /** @var array<string, ?string> */
    private array $cache = [];

    public function __construct(private readonly CommandRunner $runner) {}

    public function resolve(string $path): ?string
    {
        if (isset($this->cache[$path])) {
            return $this->cache[$path];
        }

        if ($path === '' || ! is_dir($path)) {
            return $this->cache[$path] = null;
        }

        $result = $this->runner->run(
            ['git', 'symbolic-ref', '--short', 'refs/remotes/origin/HEAD'],
            $path,
        );

        if ($result['exitCode'] !== 0) {
            return $this->cache[$path] = null;
        }

        $value = trim($result['stdout']);
        if ($value === '') {
            return $this->cache[$path] = null;
        }

        if (str_starts_with($value, 'origin/')) {
            $value = substr($value, strlen('origin/'));
        }

        return $this->cache[$path] = $value !== '' ? $value : null;
    }
}

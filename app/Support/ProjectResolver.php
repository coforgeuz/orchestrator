<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Resolves a Jira project key (e.g. "TODO") to the absolute path of the
 * working directory the agents should operate in. Per-project overrides
 * win over the default; no path is ever hardcoded in the orchestrator.
 */
final class ProjectResolver
{
    public function __construct(
        private readonly ?string $defaultPath,
        private readonly array $paths,
    ) {}

    public function resolve(string $jiraProjectKey): string
    {
        $key = strtoupper($jiraProjectKey);

        $path = $this->paths[$key] ?? $this->defaultPath;

        if (! is_string($path) || $path === '') {
            throw new RuntimeException(
                "No working-directory configured for Jira project '{$key}'. "
                . "Set TARGET_PROJECT_PATH in .env or add an entry to config/projects.php."
            );
        }

        $expanded = $this->expand($path);

        if (! is_dir($expanded)) {
            throw new RuntimeException(
                "Working directory '{$expanded}' (resolved for project '{$key}') does not exist."
            );
        }

        return $expanded;
    }

    private function expand(string $path): string
    {
        if (str_starts_with($path, '~/')) {
            $home = (string) (getenv('HOME') ?: posix_getpwuid(posix_getuid())['dir'] ?? '');
            if ($home !== '') {
                $path = $home . substr($path, 1);
            }
        }

        return $path;
    }
}

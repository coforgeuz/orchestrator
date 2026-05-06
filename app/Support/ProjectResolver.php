<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;
use RuntimeException;

/**
 * Resolves a Project (DB-backed) to the absolute path of the working
 * directory the agents should operate in. A project may have multiple
 * paths (monorepo / multi-repo); we return the one flagged is_default,
 * or the first one if none is flagged.
 */
final class ProjectResolver
{
    public function resolve(Project $project): string
    {
        $row = $project->defaultPath();

        if ($row === null) {
            throw new RuntimeException(
                "Project '{$project->name}' has no paths configured. Add one with `php artisan ai:project:path:add`."
            );
        }

        $expanded = $this->expand((string) $row->path);

        if (! is_dir($expanded)) {
            throw new RuntimeException(
                "Working directory '{$expanded}' (resolved for project '{$project->name}') does not exist."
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

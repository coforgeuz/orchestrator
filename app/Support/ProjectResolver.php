<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Agent as AgentModel;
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

        return $this->expandAndCheck($row->path, $project->name);
    }

    /**
     * Resolve the working directory for a specific agent on a project.
     * Picks the first path the agent is attached to (project_path_id),
     * falling back to the project's default path. Throws if the agent
     * has no attachment AND the project has no default path.
     */
    public function resolveForAgent(Project $project, AgentModel $agent): string
    {
        $row = $agent->projectPaths()
            ->where('project_paths.project_id', $project->id)
            ->orderBy('project_paths.id')
            ->first();

        if ($row === null) {
            throw new RuntimeException(
                "Agent '{$agent->name}' is not attached to any path on project '{$project->name}'."
            );
        }

        return $this->expandAndCheck((string) $row->path, $project->name);
    }

    private function expandAndCheck(string $rawPath, string $projectName): string
    {
        $expanded = $this->expand($rawPath);

        if (! is_dir($expanded)) {
            throw new RuntimeException(
                "Working directory '{$expanded}' (resolved for project '{$projectName}') does not exist."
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

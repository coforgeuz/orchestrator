<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Agent as AgentModel;
use App\Models\Project;
use App\Models\ProjectPath;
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
     * Picks the first path the agent is attached to (project_path_id).
     * Returns null when the agent is attached to the project but has no
     * path bound (e.g. a delegation-only role like PM) — callers may
     * leave the CLI cwd unset for such agents.
     */
    public function resolveForAgent(Project $project, AgentModel $agent): ?string
    {
        $row = $this->projectPathForAgent($project, $agent);

        if ($row === null) {
            return null;
        }

        return $this->expandAndCheck((string) $row->path, $project->name);
    }

    /**
     * Same lookup as resolveForAgent() but returns the ProjectPath row
     * (or null) instead of the expanded string. Callers that need to
     * derive sibling paths (e.g. WorktreeManager) work off the ProjectPath
     * model so they share one canonical resolution rule.
     */
    public function projectPathForAgent(Project $project, AgentModel $agent): ?ProjectPath
    {
        return $agent->projectPaths()
            ->where('project_paths.project_id', $project->id)
            ->orderBy('project_paths.id')
            ->first();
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
                $path = $home.substr($path, 1);
            }
        }

        return $path;
    }
}

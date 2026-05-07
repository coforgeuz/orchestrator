<?php

declare(strict_types=1);

namespace App\Agents;

use App\AI\Contracts\ProviderRegistry;
use App\Models\Agent as AgentModel;
use App\Models\Project;
use RuntimeException;

/**
 * Builds an Agent (or role-specific subclass) for the requested
 * (project, role) pair. Lookup is DB-backed: each project assigns
 * one or more agents through the agent_project pivot, and each
 * agent owns its own skill prompt and AI driver.
 */
final class AgentFactory
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly SystemPromptWrapper $wrapper = new SystemPromptWrapper(),
    ) {}

    public function make(Project $project, Role|string $role): Agent
    {
        return $this->build($project, $this->resolveModel($project, $role));
    }

    public function resolveModel(Project $project, Role|string $role): AgentModel
    {
        $resolved = $role instanceof Role ? $role : (Role::tryFrom($role) ?? throw new RuntimeException(
            "Unknown agent role '{$role}'. Allowed: " . implode(', ', array_map(static fn (Role $r) => $r->value, Role::cases()))
        ));

        $model = $project->agents()
            ->where('role', $resolved->value)
            ->where('agents.enabled', true)
            ->orderBy('agents.id')
            ->first();

        if (! $model instanceof AgentModel) {
            throw new RuntimeException(
                "Project '{$project->name}' has no enabled agent for role '{$resolved->value}' attached to any path."
            );
        }

        return $model;
    }

    public function build(Project $project, AgentModel $model): Agent
    {
        $resolved = Role::tryFrom($model->role) ?? throw new RuntimeException(
            "Agent '{$model->name}' has unknown role '{$model->role}'."
        );

        // Framework rules (JSON contract, action discriminator, parse-retry
        // awareness) wrap whatever the user wrote in agents.skill — users can
        // shape domain expertise but cannot override how the orchestrator
        // talks to its agents.
        $userSkill = (string) $model->skill;
        $systemPrompt = $this->wrapper->wrap($resolved, $userSkill);

        $class = (string) ($model->class_override ?: $resolved->defaultClass() ?: Agent::class);
        if (! class_exists($class) || ! is_a($class, Agent::class, allow_string: true)) {
            throw new RuntimeException("Agent '{$model->name}' has an invalid class '{$class}'.");
        }

        $driverName = $model->driver?->name;
        $driver = $this->providers->resolve($driverName);

        return new $class(role: $resolved, systemPrompt: $systemPrompt, driver: $driver);
    }
}

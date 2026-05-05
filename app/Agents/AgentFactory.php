<?php

declare(strict_types=1);

namespace App\Agents;

use App\AI\Contracts\ProviderRegistry;
use RuntimeException;

/**
 * Builds an Agent (or role-specific subclass) for a configured role.
 *
 * The orchestrator depends on this factory and not on concrete agent
 * classes — adding a new role means adding a config entry, optionally
 * extending Agent if the role has structured output (like the PM).
 */
final class AgentFactory
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly array $config,
    ) {}

    public function make(Role|string $role): Agent
    {
        $resolved = $role instanceof Role ? $role : (Role::tryFrom($role) ?? throw new RuntimeException(
            "Unknown agent role '{$role}'. Allowed values: " . implode(', ', array_map(static fn (Role $r) => $r->value, Role::cases()))
        ));

        $entry = $this->config['roles'][$resolved->value] ?? null;

        if (! is_array($entry)) {
            throw new RuntimeException("Unknown agent role '{$resolved->value}'. Add it to config/agents.php.");
        }

        $system = (string) ($entry['system'] ?? '');
        if ($system === '') {
            throw new RuntimeException("Role '{$resolved->value}' is missing a system prompt.");
        }

        $class = (string) ($entry['class'] ?? Agent::class);
        if (! class_exists($class) || ! is_a($class, Agent::class, allow_string: true)) {
            throw new RuntimeException("Role '{$resolved->value}' has an invalid class '{$class}'.");
        }

        $driver = $this->providers->resolve($entry['driver'] ?? null);

        return new $class(role: $resolved, systemPrompt: $system, driver: $driver);
    }
}

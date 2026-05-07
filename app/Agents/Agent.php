<?php

declare(strict_types=1);

namespace App\Agents;

use App\AI\Contracts\LlmDriver;

/**
 * Base agent. Concrete roles either use this as-is (config-only) or
 * extend it for behaviour beyond plain prompt-in / text-out (see
 * Roles\ProjectManagerAgent for an example).
 *
 * Single responsibility: hand off a system+user prompt to the configured
 * driver and return the result. Anything else — context assembly,
 * dependency waiting, post-processing — belongs in the orchestrator.
 */
class Agent
{
    public function __construct(
        protected readonly Role $role,
        protected readonly string $systemPrompt,
        protected readonly LlmDriver $driver,
    ) {}

    public function execute(
        string $userPrompt,
        ?string $workingDirectory = null,
        ?\Closure $onProcessStarted = null,
        ?\Closure $onChunk = null,
    ): string {
        return $this->driver->generate(
            systemPrompt: $this->systemPrompt,
            userPrompt: $userPrompt,
            workingDirectory: $workingDirectory,
            onProcessStarted: $onProcessStarted,
            onChunk: $onChunk,
        );
    }

    public function role(): Role
    {
        return $this->role;
    }

    public function driverName(): string
    {
        return $this->driver->name();
    }
}

<?php

declare(strict_types=1);

namespace App\AI\Contracts;

/**
 * Abstraction over the provider catalogue. Lets the agent layer depend on
 * the resolution behaviour without being coupled to the concrete
 * config-backed implementation — and lets tests substitute fakes.
 */
interface ProviderRegistry
{
    public function resolve(?string $driverName = null): LlmDriver;
}

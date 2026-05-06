<?php

declare(strict_types=1);

use App\AI\Contracts\ProviderRegistry;
use App\AI\ProviderResolver;
use App\Agents\AgentFactory;
use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Support\ProjectResolver;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TrackerManager;

it('registers ai-team singletons', function (): void {
    expect(app(AdfFlattener::class))->toBe(app(AdfFlattener::class));
    expect(app(JqlBuilder::class))->toBe(app(JqlBuilder::class));
    expect(app(ProjectResolver::class))->toBeInstanceOf(ProjectResolver::class);
    expect(app(AgentFactory::class))->toBeInstanceOf(AgentFactory::class);
    expect(app(ProviderRegistry::class))->toBeInstanceOf(ProviderResolver::class);
    expect(app(TrackerRegistry::class))->toBeInstanceOf(TrackerManager::class);
    expect(app(TaskOrchestrator::class))->toBeInstanceOf(\App\Orchestration\Orchestrator::class);
});

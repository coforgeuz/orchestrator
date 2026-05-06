<?php

declare(strict_types=1);

namespace App\Providers;

use App\AI\Contracts\ProviderRegistry;
use App\AI\ProviderResolver as AiProviderResolver;
use App\Agents\AgentFactory;
use App\GitHub\Contracts\CommandRunner;
use App\GitHub\ProcessCommandRunner;
use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Orchestration\Orchestrator;
use App\Support\ProjectResolver;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TrackerManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class AiTeamServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AdfFlattener::class);
        $this->app->singleton(JqlBuilder::class);
        $this->app->singleton(CommandRunner::class, ProcessCommandRunner::class);

        $this->app->singleton(AiProviderResolver::class, fn (): AiProviderResolver => new AiProviderResolver());
        $this->app->bind(ProviderRegistry::class, AiProviderResolver::class);

        $this->app->singleton(AgentFactory::class, function (Application $app): AgentFactory {
            return new AgentFactory(providers: $app->make(ProviderRegistry::class));
        });

        $this->app->singleton(ProjectResolver::class, fn (): ProjectResolver => new ProjectResolver());

        $this->app->singleton(TrackerRegistry::class, function (Application $app): TrackerRegistry {
            return new TrackerManager(container: $app);
        });

        $this->app->bind(TaskOrchestrator::class, Orchestrator::class);
    }
}

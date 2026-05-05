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

/**
 * Wires the ai-team bounded context. Keeping bindings here (instead of in
 * AppServiceProvider) means the rest of the app can come and go without
 * dragging this with it — and a future second binding context can sit in
 * its own provider.
 */
final class AiTeamServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AdfFlattener::class);
        $this->app->singleton(JqlBuilder::class);
        $this->app->singleton(CommandRunner::class, ProcessCommandRunner::class);

        $this->app->singleton(AiProviderResolver::class, function (Application $app): AiProviderResolver {
            return new AiProviderResolver(
                config: (array) $app['config']->get('ai', []),
            );
        });

        $this->app->bind(ProviderRegistry::class, AiProviderResolver::class);

        $this->app->singleton(AgentFactory::class, function (Application $app): AgentFactory {
            return new AgentFactory(
                providers: $app->make(ProviderRegistry::class),
                config: (array) $app['config']->get('agents', []),
            );
        });

        $this->app->singleton(ProjectResolver::class, function (Application $app): ProjectResolver {
            $config = $app['config']->get('projects', []);

            return new ProjectResolver(
                defaultPath: $config['default_path'] ?? null,
                paths: $config['paths'] ?? [],
            );
        });

        $this->app->singleton(TrackerRegistry::class, function (Application $app): TrackerRegistry {
            return new TrackerManager(
                container: $app,
                config: (array) $app['config']->get('trackers', []),
            );
        });

        $this->app->bind(TaskOrchestrator::class, Orchestrator::class);
    }
}

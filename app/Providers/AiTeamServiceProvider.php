<?php

declare(strict_types=1);

namespace App\Providers;

use App\Agents\AgentFactory;
use App\AI\Contracts\ProviderRegistry;
use App\AI\ProviderResolver as AiProviderResolver;
use App\GitHub\BranchNamer;
use App\GitHub\Contracts\CommandRunner;
use App\GitHub\ProcessCommandRunner;
use App\GitHub\WorktreeManager;
use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Orchestration\Contracts\TaskOrchestrator;
use App\Orchestration\Orchestrator;
use App\Support\ProjectResolver;
use App\Support\SystemLogWriter;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TrackerManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class AiTeamServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AdfFlattener::class);
        $this->app->singleton(JqlBuilder::class);
        $this->app->singleton(CommandRunner::class, ProcessCommandRunner::class);
        $this->app->singleton(BranchNamer::class);
        $this->app->singleton(WorktreeManager::class);

        $this->app->singleton(AiProviderResolver::class, fn (): AiProviderResolver => new AiProviderResolver);
        $this->app->bind(ProviderRegistry::class, AiProviderResolver::class);

        $this->app->singleton(AgentFactory::class, function (Application $app): AgentFactory {
            return new AgentFactory(providers: $app->make(ProviderRegistry::class));
        });

        $this->app->singleton(ProjectResolver::class, fn (): ProjectResolver => new ProjectResolver);

        $this->app->singleton(TrackerRegistry::class, function (Application $app): TrackerRegistry {
            return new TrackerManager(container: $app);
        });

        $this->app->bind(TaskOrchestrator::class, Orchestrator::class);
    }

    public function boot(): void
    {
        // Capture queue worker lifecycle into system_logs so the admin
        // System logs page has something to show without us having to
        // tail an stdout file.
        Event::listen(JobProcessing::class, function (JobProcessing $e): void {
            SystemLogWriter::queue('info', "job processing: {$e->job->resolveName()}", [
                'job_id' => $e->job->getJobId(),
                'connection' => $e->connectionName,
                'queue' => $e->job->getQueue(),
                'attempts' => $e->job->attempts(),
            ], action: 'job.processing');
        });
        Event::listen(JobProcessed::class, function (JobProcessed $e): void {
            SystemLogWriter::queue('info', "job processed: {$e->job->resolveName()}", [
                'job_id' => $e->job->getJobId(),
                'connection' => $e->connectionName,
                'queue' => $e->job->getQueue(),
            ], action: 'job.processed');
        });
        Event::listen(JobFailed::class, function (JobFailed $e): void {
            SystemLogWriter::queue('error', "job failed: {$e->job->resolveName()} — {$e->exception->getMessage()}", [
                'job_id' => $e->job->getJobId(),
                'connection' => $e->connectionName,
                'queue' => $e->job->getQueue(),
                'exception' => $e->exception::class,
            ], action: 'job.failed');
        });
        Event::listen(JobReleasedAfterException::class, function (JobReleasedAfterException $e): void {
            SystemLogWriter::queue('warning', "job released after exception: {$e->job->resolveName()}", [
                'job_id' => $e->job->getJobId(),
                'connection' => $e->connectionName,
                'queue' => $e->job->getQueue(),
                'attempts' => $e->job->attempts(),
            ], action: 'job.released');
        });
    }
}

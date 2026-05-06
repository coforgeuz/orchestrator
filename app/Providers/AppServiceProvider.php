<?php

namespace App\Providers;

use App\Support\ProcessControl\DevProcessControl;
use App\Support\ProcessControl\ProcessControl;
use App\Support\ProcessControl\SupervisorProcessControl;
use App\Support\Settings;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ProcessControl::class, function ($app) {
            return $app->environment('local')
                ? new DevProcessControl()
                : new SupervisorProcessControl();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::defaultView('vendor.pagination.admin');
        Paginator::defaultSimpleView('vendor.pagination.admin');

        // Heartbeat for the queue worker. `Looping` fires every iteration of
        // the worker (even idle), so a recent timestamp here proves a worker
        // is alive. We swallow exceptions so a misconfigured DB never breaks
        // the worker process itself.
        Queue::looping(static function (): void {
            try {
                Settings::set('queue_worker_last_tick', (string) now()->getTimestamp());
            } catch (Throwable) {
                // ignored — diagnostics must never crash the worker
            }
        });

        Queue::after(static function (JobProcessed $event): void {
            try {
                Settings::set('queue_worker_last_processed', (string) now()->getTimestamp());
            } catch (Throwable) {
            }
        });

        Queue::failing(static function (JobFailed $event): void {
            try {
                Settings::set('queue_worker_last_failed', (string) now()->getTimestamp());
            } catch (Throwable) {
            }
        });
    }
}

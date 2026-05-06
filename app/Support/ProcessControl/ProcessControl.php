<?php

declare(strict_types=1);

namespace App\Support\ProcessControl;

/**
 * Mode-agnostic facade over "is the long-running daemon up?" and "make it
 * up/down". Two services are addressable by string id:
 *   - "poller"  → `php artisan task:poll`
 *   - "queue"   → `php artisan queue:work`
 *
 * Two implementations:
 *   - DevProcessControl (APP_ENV=local)        — spawns detached php
 *     processes, tracks them by PID file under storage/app/pids/.
 *   - SupervisorProcessControl (everything else) — shells out to
 *     `supervisorctl` against the configured config and program names.
 */
interface ProcessControl
{
    public const SERVICES = ['poller', 'queue'];

    /**
     * @return array{ok: bool, message: string}
     */
    public function start(string $service): array;

    /**
     * @return array{ok: bool, message: string}
     */
    public function stop(string $service): array;

    /**
     * @return array{ok: bool, message: string}
     */
    public function restart(string $service): array;

    /**
     * @return array{running: bool, detail: string}
     */
    public function status(string $service): array;

    /** "dev" or "prod". Drives which buttons the dashboard renders. */
    public function mode(): string;

    /**
     * Optional human-readable description of where this implementation
     * gets its state from (PID file path, supervisor config path, …).
     */
    public function source(): string;
}

<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Tasks\Contracts\TaskTracker;
use App\Tasks\Contracts\TrackerRegistry;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * Resolves a TaskTracker by name. Adding a new tracker = add it to
 * config/trackers.php; the orchestrator/poller never need to change.
 */
final class TrackerManager implements TrackerRegistry
{
    public function __construct(
        private readonly Container $container,
        private readonly array $config,
    ) {}

    public function get(?string $name = null): TaskTracker
    {
        $resolved = $name !== null && $name !== '' ? $name : (string) ($this->config['default'] ?? '');

        if ($resolved === '') {
            throw new RuntimeException('No default tracker configured. Set TRACKER in .env.');
        }

        $entry = $this->config['trackers'][$resolved] ?? null;
        if (! is_array($entry)) {
            throw new RuntimeException("Unknown tracker '{$resolved}'. Add it to config/trackers.php.");
        }

        $class = (string) ($entry['driver'] ?? '');
        if (! class_exists($class) || ! is_a($class, TaskTracker::class, allow_string: true)) {
            throw new RuntimeException("Tracker '{$resolved}' has invalid driver '{$class}'.");
        }

        return $this->container->makeWith($class, $entry['options'] ?? []);
    }

    public function available(): array
    {
        return array_keys((array) ($this->config['trackers'] ?? []));
    }
}

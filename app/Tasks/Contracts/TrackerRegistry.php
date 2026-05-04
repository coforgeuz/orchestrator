<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

interface TrackerRegistry
{
    public function get(?string $name = null): TaskTracker;

    /**
     * @return list<string>
     */
    public function available(): array;
}

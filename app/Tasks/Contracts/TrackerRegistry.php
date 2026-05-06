<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Models\Project;

interface TrackerRegistry
{
    /**
     * Build a tracker bound to the given project's tracker config and
     * its assigned agents' tracker identities.
     */
    public function for(Project $project): TaskTracker;

    /**
     * @return list<string> supported tracker types (jira|trello|clickup)
     */
    public function types(): array;
}

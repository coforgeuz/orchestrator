<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Models\Project;
use App\Models\TrackerConfig;

interface TrackerRegistry
{
    /**
     * Build a tracker bound to the given project's tracker config and
     * its assigned agents' tracker identities.
     */
    public function for(Project $project): TaskTracker;

    /**
     * Build a tracker from a TrackerConfig alone (no project, no agent
     * identities). Used by admin endpoints that need workspace-level
     * calls — e.g. listing projects to populate a create-project form.
     */
    public function forConfig(TrackerConfig $config): TaskTracker;

    /**
     * @return list<string> supported tracker types (jira|trello|clickup)
     */
    public function types(): array;
}

<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Jira\AdfFlattener;
use App\Jira\JqlBuilder;
use App\Models\Project;
use App\Models\TrackerConfig;
use App\Tasks\Contracts\TaskTracker;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\Trackers\Jira\JiraTracker;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * Builds a TaskTracker bound to a project. The project's tracker_config
 * row supplies workspace credentials; the project's tracker_project_key
 * and per-project JQL/priority overrides shape what the tracker queries;
 * each assigned agent contributes its own per-tracker identity for
 * comments and assignments.
 */
final class TrackerManager implements TrackerRegistry
{
    public function __construct(
        private readonly Container $container,
    ) {}

    public function for(Project $project): TaskTracker
    {
        $config = $project->trackerConfig;
        if ($config === null) {
            throw new RuntimeException("Project '{$project->name}' has no tracker config.");
        }
        if (! $config->enabled) {
            throw new RuntimeException("Tracker config '{$config->name}' is disabled.");
        }

        return match ($config->type) {
            'jira' => $this->makeJira($project),
            default => throw new RuntimeException(
                "Tracker type '{$config->type}' is not supported yet."
            ),
        };
    }

    public function types(): array
    {
        return ['jira'];
    }

    public function forConfig(TrackerConfig $config): TaskTracker
    {
        if (! $config->enabled) {
            throw new RuntimeException("Tracker config '{$config->name}' is disabled.");
        }

        return match ($config->type) {
            'jira' => $this->makeJiraFromConfig($config),
            default => throw new RuntimeException(
                "Tracker type '{$config->type}' is not supported yet."
            ),
        };
    }

    /**
     * Build a JiraTracker from a TrackerConfig alone — no project, no
     * agent identities. Project-scoped fields (projectKey, jqlTemplate,
     * labels) get empty defaults: this constructor path is only used by
     * workspace-level endpoints like listProjects() that never touch
     * those fields.
     */
    private function makeJiraFromConfig(TrackerConfig $config): JiraTracker
    {
        $opts = (array) ($config->options ?? []);

        return new JiraTracker(
            adf: $this->container->make(AdfFlattener::class),
            jql: $this->container->make(JqlBuilder::class),
            baseUrl: rtrim((string) $config->base_url, '/'),
            email: (string) $config->email,
            token: (string) $config->api_token,
            projectKey: '',
            jqlTemplate: '',
            fields: [],
            maxResults: (int) ($opts['max_results'] ?? 50),
            timeout: (int) ($opts['timeout'] ?? 30),
            minPriorities: [],
            identities: [],
            accountId: (string) $config->account_id,
            labels: [],
        );
    }

    private function makeJira(Project $project): JiraTracker
    {
        $config = $project->trackerConfig;
        $opts = (array) ($config->options ?? []);

        $fields = (array) ($opts['fields'] ?? [
            'summary', 'description', 'status', 'priority', 'issuetype',
            'assignee', 'comment', 'statuscategorychangedate', 'updated',
            'labels',
        ]);

        $jqlTemplate = (string) ($project->jql_template
            ?: ($opts['jql_template']
                ?? 'project = {project} AND status = "To Do" AND (assignee in ({assignees}) OR labels in ({labels})) ORDER BY priority DESC, created ASC'));

        $minPriorities = $project->min_priorities ?? (array) ($opts['min_priorities'] ?? []);

        $identities = [];
        $labels = [];
        foreach ($project->agents()->with('identities')->get()->unique('id') as $agent) {
            $identity = $agent->identities->firstWhere('tracker_config_id', $config->id);
            if ($identity !== null) {
                $identities[$agent->role] = [
                    'email' => (string) $identity->email,
                    'token' => (string) $identity->api_token,
                    'accountId' => (string) $identity->account_id,
                ];
            }
            foreach ((array) ($agent->labels ?? []) as $lbl) {
                if (is_string($lbl) && trim($lbl) !== '') {
                    $labels[] = trim($lbl);
                }
            }
        }
        $labels = array_values(array_unique($labels));

        return new JiraTracker(
            adf: $this->container->make(AdfFlattener::class),
            jql: $this->container->make(JqlBuilder::class),
            baseUrl: rtrim((string) $config->base_url, '/'),
            email: (string) $config->email,
            token: (string) $config->api_token,
            projectKey: (string) $project->tracker_project_key,
            jqlTemplate: $jqlTemplate,
            fields: array_values($fields),
            maxResults: (int) ($opts['max_results'] ?? 50),
            timeout: (int) ($opts['timeout'] ?? 60),
            minPriorities: array_values(array_filter(array_map('trim', (array) $minPriorities))),
            identities: $identities,
            accountId: (string) $config->account_id,
            labels: $labels,
        );
    }
}

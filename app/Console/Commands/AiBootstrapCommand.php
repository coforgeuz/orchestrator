<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agents\Role;
use App\Agents\Roles\CyberSecurityEngineerAgent;
use App\Agents\Roles\ProjectManagerAgent;
use App\Models\Agent;
use App\Models\AgentTrackerIdentity;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\ProjectPath;
use App\Models\TrackerConfig;
use App\Support\DefaultSkills;
use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('ai:bootstrap {--force : Overwrite existing rows}')]
#[Description('One-time import of existing .env + .claude/skills/* into the ai-team DB.')]
final class AiBootstrapCommand extends Command
{
    public function handle(): int
    {
        $this->seedSettings();
        $this->seedDrivers();
        $tracker = $this->seedTracker();
        $project = $this->seedProject($tracker);
        $this->seedAgents($project, $tracker);

        $this->components->info('ai-team bootstrap complete.');
        $this->components->info('You can now remove ai-team-specific keys from .env and the .claude/skills/<role> folders.');

        return self::SUCCESS;
    }

    private function seedSettings(): void
    {
        $this->setIfMissing('logging_enabled', env('AI_TEAM_LOG_ENABLED', true) ? '1' : '0');
        $this->setIfMissing('worker_enabled', env('AI_TEAM_WORKER_ENABLED', true) ? '1' : '0');
        $this->setIfMissing('job_timeout', (string) env('AI_TEAM_JOB_TIMEOUT', 1800));
        $this->setIfMissing('log_output_max', (string) env('AI_TEAM_LOG_OUTPUT_MAX', 4000));
        $this->setIfMissing('status_in_progress', (string) env('TRACKER_STATUS_IN_PROGRESS', 'In Progress'));
        $this->setIfMissing('status_review', (string) env('TRACKER_STATUS_REVIEW', 'Review'));
        $this->setIfMissing('poll_interval', (string) env('JIRA_POLL_INTERVAL', 5));
        Settings::flush();
        $this->components->info('Seeded ai_settings.');
    }

    private function setIfMissing(string $key, string $value): void
    {
        if (Settings::get($key) !== null && ! $this->option('force')) {
            return;
        }
        Settings::set($key, $value);
    }

    private function seedDrivers(): void
    {
        $rows = [
            [
                'name' => 'claude-api', 'transport' => 'api', 'provider' => 'anthropic',
                'model' => env('ANTHROPIC_MODEL', 'claude-opus-4-7'),
                'api_key' => (string) env('ANTHROPIC_API_KEY', ''),
            ],
            [
                'name' => 'gemini-api', 'transport' => 'api', 'provider' => 'gemini',
                'model' => env('GEMINI_MODEL', 'gemini-2.5-pro'),
                'api_key' => (string) env('GEMINI_API_KEY', ''),
            ],
            [
                'name' => 'claude-cli', 'transport' => 'cli',
                'binary' => env('CLAUDE_BINARY', 'claude'),
                // stream-json + verbose makes claude emit one JSON event
                // per line (system / assistant text / tool_use / tool_result
                // / result). The CLI driver parses these so the live panel
                // shows clean text and the orchestrator gets the canonical
                // assistant response from the final `result` event.
                'args' => ['--dangerously-skip-permissions', '-p', '--output-format', 'stream-json', '--verbose'],
                'timeout' => (int) env('CLAUDE_CLI_TIMEOUT', 600),
            ],
            [
                'name' => 'gemini-cli', 'transport' => 'cli',
                'binary' => env('GEMINI_BINARY', 'gemini'),
                'args' => ['-p'],
                'timeout' => (int) env('GEMINI_CLI_TIMEOUT', 600),
            ],
            [
                'name' => 'agent-cli', 'transport' => 'cli',
                'binary' => env('AGENT_BINARY', 'agent'),
                'args' => [],
                'timeout' => (int) env('AGENT_CLI_TIMEOUT', 600),
            ],
        ];

        $defaultName = (string) env('AI_DEFAULT_DRIVER', 'claude-cli');

        foreach ($rows as $row) {
            $row['is_default'] = ($row['name'] === $defaultName);
            $row['enabled'] = true;

            $existing = AiDriver::where('name', $row['name'])->first();
            if ($existing && ! $this->option('force')) {
                continue;
            }

            AiDriver::updateOrCreate(['name' => $row['name']], $row);
        }

        $this->components->info('Seeded ai_drivers (default = '.$defaultName.').');
    }

    private function seedTracker(): TrackerConfig
    {
        $name = 'jira-default';
        $existing = TrackerConfig::where('name', $name)->first();
        if ($existing && ! $this->option('force')) {
            $this->components->info("Tracker config '{$name}' already exists, skipping.");

            return $existing;
        }

        $tracker = TrackerConfig::updateOrCreate(['name' => $name], [
            'type' => 'jira',
            'base_url' => rtrim((string) env('JIRA_BASE_URL', ''), '/'),
            'email' => (string) env('JIRA_EMAIL', ''),
            'api_token' => (string) env('JIRA_API_TOKEN', ''),
            'account_id' => (string) env('JIRA_ACCOUNT_ID', ''),
            'options' => [
                'fields' => ['summary', 'description', 'status', 'priority', 'issuetype', 'assignee', 'comment', 'statuscategorychangedate', 'updated'],
                'jql_template' => (string) env('JIRA_JQL', 'project = {project} AND status = "To Do" AND assignee = currentUser() ORDER BY priority DESC, created ASC'),
                'max_results' => (int) env('JIRA_MAX_RESULTS', 50),
                'timeout' => (int) env('JIRA_HTTP_TIMEOUT', 60),
                'min_priorities' => array_values(array_filter(array_map('trim', explode(',', (string) env('JIRA_MIN_PRIORITIES', ''))))),
            ],
            'enabled' => true,
        ]);

        $this->components->info("Seeded tracker_config '{$name}'.");

        return $tracker;
    }

    private function seedProject(TrackerConfig $tracker): Project
    {
        $key = (string) env('JIRA_PROJECT_KEY', '');
        if ($key === '') {
            $this->components->warn('JIRA_PROJECT_KEY is empty, skipping project creation.');

            return Project::firstOrCreate(['name' => 'default'], [
                'tracker_config_id' => $tracker->id,
                'tracker_project_key' => 'PLACEHOLDER',
                'enabled' => false,
            ]);
        }

        $name = strtolower($key);
        $project = Project::firstOrCreate(
            ['name' => $name],
            [
                'tracker_config_id' => $tracker->id,
                'tracker_project_key' => strtoupper($key),
                'enabled' => true,
            ],
        );

        $path = (string) env('TARGET_PROJECT_PATH', '');
        if ($path !== '' && $project->paths()->where('path', $path)->doesntExist()) {
            ProjectPath::create([
                'project_id' => $project->id,
                'path' => $path,
                'is_default' => true,
            ]);
        }

        $this->components->info("Seeded project '{$name}' (Jira key {$key}).");

        return $project;
    }

    private function seedAgents(Project $project, TrackerConfig $tracker): void
    {
        $defaultDriver = AiDriver::where('is_default', true)->first()
            ?? AiDriver::orderBy('id')->first();

        $roleEnvs = [
            Role::ProjectManager->value => ['skill' => 'project-manager',         'class' => ProjectManagerAgent::class,        'envPrefix' => 'PM',       'driverEnv' => 'AGENT_PM_DRIVER'],
            Role::Backend->value => ['skill' => 'backend-engineer',        'class' => null,                              'envPrefix' => 'BACKEND',  'driverEnv' => 'AGENT_BACKEND_DRIVER'],
            Role::Frontend->value => ['skill' => 'frontend-engineer',       'class' => null,                              'envPrefix' => 'FRONTEND', 'driverEnv' => 'AGENT_FRONTEND_DRIVER'],
            Role::Qa->value => ['skill' => 'qa-engineer',             'class' => null,                              'envPrefix' => 'QA',       'driverEnv' => 'AGENT_QA_DRIVER'],
            Role::Security->value => ['skill' => 'cyber-security-engineer', 'class' => CyberSecurityEngineerAgent::class, 'envPrefix' => 'SECURITY', 'driverEnv' => 'AGENT_SECURITY_DRIVER'],
        ];

        foreach ($roleEnvs as $role => $info) {
            $skillBody = $this->loadSkill($info['skill']);
            if ($skillBody === null) {
                $this->components->warn("Skill file for {$role} missing — skipping agent.");

                continue;
            }

            $driverName = (string) env($info['driverEnv'], '');
            $driver = $driverName !== ''
                ? AiDriver::where('name', $driverName)->first()
                : null;

            $agentName = "default-{$role}";
            $agent = Agent::updateOrCreate(['name' => $agentName], [
                'role' => $role,
                'skill' => $skillBody,
                'class_override' => $info['class'],
                'driver_id' => $driver?->id ?? $defaultDriver?->id,
                'enabled' => true,
            ]);

            // Attach the agent to every existing path on this project.
            $now = now();
            foreach ($project->paths as $path) {
                DB::table('agent_project_path')->updateOrInsert(
                    ['agent_id' => $agent->id, 'project_path_id' => $path->id],
                    ['project_id' => $project->id, 'updated_at' => $now, 'created_at' => $now],
                );
            }

            $email = (string) env("JIRA_{$info['envPrefix']}_EMAIL", '');
            $token = (string) env("JIRA_{$info['envPrefix']}_API_TOKEN", '');
            $accountId = (string) env("JIRA_{$info['envPrefix']}_ACCOUNT_ID", '');

            if ($email !== '' || $token !== '' || $accountId !== '') {
                AgentTrackerIdentity::updateOrCreate(
                    ['agent_id' => $agent->id, 'tracker_config_id' => $tracker->id],
                    ['email' => $email, 'api_token' => $token, 'account_id' => $accountId],
                );
            }
        }

        $this->components->info('Seeded agents and assigned them to the project.');
    }

    private function loadSkill(string $name): ?string
    {
        $role = match ($name) {
            'project-manager' => Role::ProjectManager,
            'backend-engineer' => Role::Backend,
            'frontend-engineer' => Role::Frontend,
            'qa-engineer' => Role::Qa,
            'cyber-security-engineer' => Role::Security,
            default => null,
        };

        return $role !== null ? DefaultSkills::loadFor($role) : null;
    }
}

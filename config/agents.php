<?php

declare(strict_types=1);

use App\Agents\Role;
use App\Agents\Roles\CyberSecurityEngineerAgent;
use App\Agents\Roles\ProjectManagerAgent;
use App\Support\Skill;

/*
|--------------------------------------------------------------------------
| Agent roles
|--------------------------------------------------------------------------
| Each role pairs a system prompt with a default driver. The Orchestrator
| instantiates an agent per subtask via Agents\AgentFactory using these
| definitions.
|
| System prompts live as Claude Code skill files under
| .claude/skills/<skill-name>/SKILL.md so they can be reviewed, diffed,
| and reused outside Laravel. Adding a role = drop a new skill folder +
| add an entry here (open/closed). Override the `driver` per role to mix
| and match providers.
*/

return [

    /*
    | Toggle structured `[ai-team]` debug logging across the orchestration
    | flow (poller, PM planning, worker delegation, finaliser). Disable in
    | production if the volume is noisy. Reads AI_TEAM_LOG_ENABLED.
    */
    'logging_enabled' => (bool) env('AI_TEAM_LOG_ENABLED', true),

    'roles' => [
        Role::ProjectManager->value => [
            'class' => ProjectManagerAgent::class,
            'driver' => env('AGENT_PM_DRIVER', null),
            'system' => Skill::load('project-manager'),
        ],

        Role::Backend->value => [
            'driver' => env('AGENT_BACKEND_DRIVER', null),
            'system' => Skill::load('backend-engineer'),
        ],

        Role::Frontend->value => [
            'driver' => env('AGENT_FRONTEND_DRIVER', null),
            'system' => Skill::load('frontend-engineer'),
        ],

        Role::Qa->value => [
            'driver' => env('AGENT_QA_DRIVER', null),
            'system' => Skill::load('qa-engineer'),
        ],

        Role::Security->value => [
            'class' => CyberSecurityEngineerAgent::class,
            'driver' => env('AGENT_SECURITY_DRIVER', null),
            'system' => Skill::load('cyber-security-engineer'),
        ],
    ],
];

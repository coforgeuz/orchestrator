# ai-team

Multi-agent task runner. Polls one or more trackers (Jira / Trello / ClickUp)
for tasks assigned to the configured account, has a PM agent break each task
into a plan, dispatches role agents (backend / frontend / qa / security) to
execute it inside the project's working directory, opens a PR, and moves the
issue through the workflow — all on a Laravel queue.

All ai-team configuration lives in the database (no `.env` editing required
after bootstrap). Multiple projects, multiple Jira workspaces, and per-agent
tracker identities are first-class.

## How it works

```
Project (DB) ──► TaskPoller ──► Orchestrator ──► PM agent ──► PlanItems
                                                                   │
                                                      (per subtask)│
                                                                   ▼
                                          RunAgentTask ──► role agent (CLI/API)
                                                   │           │
                                                   │           └─ writes files
                                                   ▼
                                          FinalizeRun ──► open PR, comment, transition
```

Key behaviours:

- **Multi-project polling**: every tick, the poller iterates every enabled
  `projects` row and asks its tracker for the open queue.
- **Multi-Jira**: `tracker_configs` rows hold workspace credentials; multiple
  projects can share one Jira workspace (each with its own project key) or
  use distinct ones.
- **Multiple paths per project**: a `Project` may have many `project_paths`
  (e.g. monorepo + companion repo). One is flagged `is_default` for now.
- **Per-agent tracker identities**: `agent_tracker_identities` lets each
  agent post comments and accept assignments under its own Jira account.
- **Returned tasks**: when an issue moves back to To Do, the PM only sees
  comments added since the previous run.
- **Clarification pause**: any agent can emit
  `[NEEDS_CLARIFICATION] … [/NEEDS_CLARIFICATION]`. The worker posts a
  `[PM]`/`[BE]`/`[FE]`/`[QA]`/`[SEC]` comment to the tracker, marks the run
  paused, and cascades the pause to siblings.

## Project layout

```
.claude/skills/          (empty — agent skills now live in agents.skill)
app/
  AI/                    LLM drivers (CLI, Prism), DB-backed ProviderResolver
  Agents/                Role enum, AgentFactory, base Agent + role classes
    Outputs/             strict DTOs + OutputParser
    Roles/               ProjectManagerAgent, CyberSecurityEngineerAgent
  Console/Commands/      task:poll + ai:* CRUD commands
  GitHub/                Branch naming, PR opening
  Jira/                  ADF flattener, JQL builder
  Models/                Run, TaskRun, AgentMessage, SeenTask,
                         AiSetting, AiDriver, TrackerConfig, Project,
                         ProjectPath, Agent, AgentTrackerIdentity
  Orchestration/         Orchestrator, PromptComposer, DependencyChecker, jobs
  Providers/             AiTeamServiceProvider
  Support/               AiTeamLog, ProjectResolver, Settings
  Tasks/
    Contracts/             TaskTracker, TrackerRegistry
    Trackers/              JiraTracker etc.
    TaskPoller.php
database/migrations/     +ai_settings, ai_drivers, tracker_configs, projects,
                         project_paths, agents, agent_tracker_identities,
                         agent_project; runs.project_id
```

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

If you previously had ai-team configured via `.env`, run the one-time import:

```bash
php artisan ai:bootstrap
```

This reads existing JIRA/AI keys plus `.claude/skills/<role>/SKILL.md` files
and seeds `ai_drivers`, `tracker_configs`, the default `Project`, its path,
all role agents (with skills as text), per-role identities, and the
`ai_settings` knobs. After that, the env keys are dead and can be removed
from `.env`.

## Configuration

Everything is managed via artisan:

```bash
php artisan ai:list                                 # show current config
php artisan ai:setting <key> <value?>               # get or set a setting

php artisan ai:driver:add claude-cli --transport=cli --binary=claude --args=-p --default
php artisan ai:driver:add claude-api --transport=api --provider=anthropic --model=claude-opus-4-7 --api-key=...

php artisan ai:tracker:add jira-main --type=jira \
    --base-url=https://acme.atlassian.net --email=svc@acme.com --token=... --account-id=...

php artisan ai:project:add backend --tracker=jira-main --key=KAN --path=/abs/path/repo
php artisan ai:project:path:add backend /abs/path/companion --label=fe

php artisan ai:agent:add be-default --role=backend --skill-file=path/to/skill.md
php artisan ai:agent:assign be-default backend
php artisan ai:agent:identity be-default jira-main --email=be@acme.com --token=... --account-id=...
```

### Same Jira, multiple paths

Create one `tracker_config`. Create one `Project` bound to that tracker
config with the Jira project key. Add multiple `project_paths` to it.

### Different Jiras, different projects

Create one `tracker_config` per workspace. Create a `Project` per workspace
+ Jira project key, each with its own paths and assigned agents.

## Run

```bash
# 1. queue worker (long timeout — agents take minutes)
php artisan queue:work --timeout=1800

# 2. tracker poller — iterates all enabled projects each tick
php artisan task:poll
php artisan task:poll --once          # single tick, then exit
php artisan task:poll --interval=15   # override poll interval
```

## Settings (ai_settings table)

| key                    | default      | what it does                                           |
| ---------------------- | ------------ | ------------------------------------------------------ |
| `logging_enabled`      | `1`          | toggle structured `[ai-team]` log output                |
| `job_timeout`          | `1800`       | per-job worker timeout (seconds)                       |
| `log_output_max`       | `4000`       | bytes of agent output kept inline in laravel.log       |
| `status_in_progress`   | `In Progress`| target status when picking up a task                   |
| `status_review`        | `Review`     | target status when finalising a run                    |
| `poll_interval`        | `5`          | default seconds between poll ticks                     |

The only env var the runtime still reads is `DB_QUEUE_RETRY_AFTER` (must
exceed `job_timeout`).

## Adding a role

1. Add a case to `App\Agents\Role` (and a comment prefix in `commentPrefix()`).
2. Add an `app/Agents/Outputs/<Role>Output.php` DTO and a branch in `OutputParser`.
3. Run `php artisan ai:agent:add <name> --role=<new-role> --skill-file=...`
   and assign it to the projects that need it.

## Adding a tracker

1. Implement `App\Tasks\Contracts\TaskTracker` (see `JiraTracker`).
2. Add a branch in `App\Tasks\TrackerManager::for()` for the new `type`.
3. `php artisan ai:tracker:add <name> --type=<new-type> ...`.

## Data model

- `ai_settings` — KV runtime knobs.
- `ai_drivers` — one row per driver (CLI binary or Prism API model).
- `tracker_configs` — workspace-level tracker creds (Jira/Trello/ClickUp).
- `projects` — name + tracker config + project key + per-project JQL/priority.
- `project_paths` — one or more working dirs per project.
- `agents` — name + role + skill prompt + driver + class override.
- `agent_tracker_identities` — per-(agent, tracker) email/token/accountId.
- `agent_project` — pivot.
- `runs`, `task_runs`, `agent_messages`, `seen_tasks` — execution log
  (unchanged; runs gained `project_id`).

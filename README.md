# ai-team

Multi-agent task runner. Polls a tracker (Jira / Trello / ClickUp) for tasks
assigned to you, has a PM agent break each task into a plan, dispatches role
agents (backend / frontend / qa / security) to execute it inside your target
repo, opens a PR, and moves the issue through the workflow — all on a Laravel
queue.

## How it works

```
Tracker (Jira) ──poll──► TaskPoller ──► Orchestrator ──► PM agent ──► PlanItems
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

- **Returned tasks**: when an issue moves back to To Do, the PM only sees
  comments added since the previous run.
- **Clarification pause**: any agent can emit
  `[NEEDS_CLARIFICATION] … [/NEEDS_CLARIFICATION]`. The worker posts a
  `[PM]`/`[BE]`/`[FE]`/`[QA]`/`[SEC]` comment to the tracker, marks the run
  paused, and cascades the pause to siblings. Moving the issue back to To Do
  resumes the awaiting subtasks; the new comments are surfaced in the prompt.
- **Status updates**: every transition (To Do → In Progress → Review) and
  unassign is mirrored as both a tracker comment and a `[ai-team]` log line.
- **Tracker-agnostic**: orchestration depends on the `TaskTracker` port
  only. Swap providers by setting `TRACKER` in `.env`.
- **Driver-agnostic**: agents shell out to `claude` / `gemini` CLIs by
  default, or use Prism for HTTP-based providers. Mix per role via
  `AGENT_*_DRIVER` envs.

## Project layout

```
.claude/skills/          one .md per role — system prompts + JSON output schema
app/
  AI/                    LLM drivers (CLI, Prism), provider resolver
  Agents/                Role enum, AgentFactory, base Agent + role classes
    Outputs/             strict DTOs (PlanOutput, EngineerOutput, QaOutput, SecurityOutput) + OutputParser
    Roles/               ProjectManagerAgent, CyberSecurityEngineerAgent
  Console/Commands/      task:poll command
  GitHub/                Branch naming, PR opening (shells out to gh)
  Jira/                  ADF flattener, JQL builder
  Models/                Run, TaskRun, AgentMessage, SeenTask
  Orchestration/
    Orchestrator.php       starts/resumes runs, dispatches workers
    PromptComposer.php     PM + worker prompt strings
    DependencyChecker.php  per-subtask "is upstream done?"
    Jobs/RunAgentTask.php  worker job (one per subtask)
    Jobs/FinalizeRun.php   finaliser (PR + comments + transition)
  Providers/             AiTeamServiceProvider (DI bindings)
  Support/               AiTeamLog (gated logger), ProjectResolver
  Tasks/
    Contracts/             TaskTracker, TrackerRegistry ports
    Trackers/Jira|Trello|ClickUp/  adapters
    TaskPoller.php         one tick of the poll loop
    TaskItem.php, TaskComment.php  value objects
config/
  agents.php             role definitions + system prompts
  ai.php                 LLM driver registry
  trackers.php           tracker registry, status names
  projects.php           project key → working dir
database/migrations/     seen_tasks, runs, task_runs, agent_messages
```

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

Fill in `.env`:

```
# tracker
TRACKER=jira
JIRA_BASE_URL=https://<your>.atlassian.net
JIRA_EMAIL=you@example.com
JIRA_API_TOKEN=<token>
JIRA_PROJECT_KEY=KAN

# where the agents work
TARGET_PROJECT_PATH=/abs/path/to/repo

# AI driver (cli or api)
AI_MODE=cli
AI_DEFAULT_DRIVER=claude-cli
CLAUDE_BINARY=claude          # or absolute path

# auth for the github CLI (used for PRs): gh auth login outside this repo
```

Per-project working dirs (override the default per Jira project key) live in
`config/projects.php`.

## Run

Two long-running processes:

```bash
# 1. queue worker (long timeout — agents take minutes)
php artisan queue:work --timeout=1800

# 2. tracker poller (polls every 5s by default)
php artisan task:poll
```

Useful flags:

```bash
php artisan task:poll --once              # single tick, then exit
php artisan task:poll --tracker=trello    # override active tracker
php artisan task:poll --interval=15       # seconds between ticks
```

## Logs

Structured `[ai-team]` entries land in `storage/logs/laravel.log`. Toggle with
`AI_TEAM_LOG_ENABLED=false`. Output of each agent is logged on completion,
truncated to `AI_TEAM_LOG_OUTPUT_MAX` bytes (full output is on `task_runs.output`).

What gets logged:

- `poller picked up task` — new or returned issue dispatched
- `run starting`, `task transitioned`, `transition comment posted`
- `PM planning`, `PM produced plan`, `PM delegated subtask`
- `worker took task`, `worker executing agent`, `worker completed task` (with output)
- `clarification posted`, `run paused for clarification`, `resuming paused run`
- `finaliser transitioned issue`, `finaliser unassigned issue`, `run finalised`

## Tuning knobs

| env                     | default | what it does                                               |
| ----------------------- | ------- | ---------------------------------------------------------- |
| `AI_TEAM_JOB_TIMEOUT`   | 1800    | per-job worker timeout (seconds)                           |
| `DB_QUEUE_RETRY_AFTER`  | 1900    | must exceed `AI_TEAM_JOB_TIMEOUT` or jobs requeue mid-run  |
| `JIRA_HTTP_TIMEOUT`     | 60      | Jira API request timeout; client also retries 3× transient |
| `AI_TEAM_LOG_OUTPUT_MAX`| 4000    | bytes of agent output kept inline in laravel.log           |
| `CLAUDE_CLI_TIMEOUT`    | 600     | per-invocation CLI timeout (must be < `AI_TEAM_JOB_TIMEOUT`)|

## Adding a role

1. Add a case to `App\Agents\Role` (and a comment prefix in `commentPrefix()`).
2. Drop a `.claude/skills/<role>.md` skill file with the system prompt + a strict JSON output contract (use the existing files as templates).
3. Add an `app/Agents/Outputs/<Role>Output.php` DTO and a branch in `OutputParser`.
4. Register the role in `config/agents.php` (`'system' => $skill('<role>')`).
5. The PM may now plan subtasks for that role — no orchestrator change needed.

## Adding a tracker

1. Implement `App\Tasks\Contracts\TaskTracker` (see `JiraTracker` for shape).
2. Register it in `config/trackers.php` with its constructor options.
3. Set `TRACKER=<name>` in `.env`. Done.

## Data model

- `seen_tasks` — per-task fingerprint so we don't re-process an unchanged issue.
- `runs` — one row per execution; holds the issue payload snapshot, the PM's plan, status, summary, PR url.
- `task_runs` — one row per subtask in the plan, with `depends_on`, `status`, `output`.
- `agent_messages` — append-only log of agent outputs and system events per run.

<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Single source of truth for the structured Settings admin UI. Each entry
 * declares the key, its type, default, and presentational metadata. Add a
 * new row here when you introduce a new Settings::xxx() call site so the
 * admin form picks it up automatically.
 *
 * Defaults must match the call-site fallbacks in code, otherwise the UI
 * will lie about what the system uses when the row is empty.
 */
final class SettingsCatalog
{
    public const TYPE_BOOL = 'bool';

    public const TYPE_INT = 'int';

    public const TYPE_STRING = 'string';

    /**
     * @return array<int, array{
     *   key: string, type: string, default: scalar, label: string,
     *   group: string, help: string, min?: int, max?: int
     * }>
     */
    public static function all(): array
    {
        return [
            // Logging
            [
                'key' => 'logging_enabled',
                'type' => self::TYPE_BOOL,
                'default' => true,
                'group' => 'Logging',
                'label' => 'Logging enabled',
                'help' => 'Master switch for the orchestration log. When off, no agent activity rows are written.',
            ],
            [
                'key' => 'log_output_max',
                'type' => self::TYPE_INT,
                'default' => 4000,
                'group' => 'Logging',
                'label' => 'Max output length in logs',
                'help' => 'Agent output longer than this many characters is truncated in the log entry.',
                'min' => 0,
            ],

            // Workers
            [
                'key' => 'worker_enabled',
                'type' => self::TYPE_BOOL,
                'default' => true,
                'group' => 'Workers',
                'label' => 'Queue worker enabled',
                'help' => 'Whether a queue worker is expected to be running. When off, the dashboard reports the queue worker as disabled instead of "looks down" and skips the heartbeat staleness check.',
            ],
            [
                'key' => 'job_timeout',
                'type' => self::TYPE_INT,
                'default' => 1800,
                'group' => 'Workers',
                'label' => 'Worker job timeout (seconds)',
                'help' => 'How long a queued RunAgentTask job is allowed to run before the queue worker kills it.',
                'min' => 30,
            ],
            [
                'key' => 'poll_interval',
                'type' => self::TYPE_INT,
                'default' => 5,
                'group' => 'Workers',
                'label' => 'Tracker poll interval (seconds)',
                'help' => 'Default delay between tracker polls for the ai:task-poll command.',
                'min' => 1,
            ],

            // Tracker statuses
            [
                'key' => 'status_in_progress',
                'type' => self::TYPE_STRING,
                'default' => 'In Progress',
                'group' => 'Tracker statuses',
                'label' => '"In Progress" status name',
                'help' => 'Status the orchestrator transitions a ticket to when an agent picks it up.',
            ],
            [
                'key' => 'status_review',
                'type' => self::TYPE_STRING,
                'default' => 'Review',
                'group' => 'Tracker statuses',
                'label' => '"Review" status name',
                'help' => 'Status the finaliser transitions a ticket to once the run completes (PR opened).',
            ],

            // Dev process control
            [
                'key' => 'dev_php_binary',
                'type' => self::TYPE_STRING,
                'default' => '',
                'group' => 'Dev process control',
                'label' => 'CLI php binary (dev mode)',
                'help' => 'Absolute path to the CLI php binary used to spawn task:poll / queue:work in dev mode. Leave blank to auto-detect (avoids php-fpm / php-cgi).',
            ],

            // Supervisor (production)
            [
                'key' => 'supervisor_bin',
                'type' => self::TYPE_STRING,
                'default' => 'supervisorctl',
                'group' => 'Supervisor (production)',
                'label' => 'supervisorctl binary',
                'help' => 'Path to the supervisorctl binary. Leave as "supervisorctl" to use $PATH lookup.',
            ],
            [
                'key' => 'supervisor_config_path',
                'type' => self::TYPE_STRING,
                'default' => '',
                'group' => 'Supervisor (production)',
                'label' => 'supervisor config path',
                'help' => 'Absolute path to supervisord.conf. Leave blank to use the system default.',
            ],
            [
                'key' => 'supervisor_program_poller',
                'type' => self::TYPE_STRING,
                'default' => 'ai-team-poller',
                'group' => 'Supervisor (production)',
                'label' => 'Poller program name',
                'help' => 'supervisord [program:…] entry that runs `php artisan task:poll`.',
            ],
            [
                'key' => 'supervisor_program_queue',
                'type' => self::TYPE_STRING,
                'default' => 'ai-team-queue',
                'group' => 'Supervisor (production)',
                'label' => 'Queue program name',
                'help' => 'supervisord [program:…] entry that runs `php artisan queue:work`.',
            ],

            // Notifications (Telegram)
            [
                'key' => 'telegram_enabled',
                'type' => self::TYPE_BOOL,
                'default' => false,
                'group' => 'Notifications',
                'label' => 'Telegram notifications enabled',
                'help' => 'Master switch. When off, no Telegram messages are sent and inbound webhooks are 200-no-op.',
            ],
            [
                'key' => 'telegram_bot_token',
                'type' => self::TYPE_STRING,
                'default' => '',
                'group' => 'Notifications',
                'label' => 'Telegram bot token',
                'help' => 'BotFather-issued token used for outbound Bot API calls.',
            ],
            [
                'key' => 'telegram_bot_username',
                'type' => self::TYPE_STRING,
                'default' => '',
                'group' => 'Notifications',
                'label' => 'Telegram bot username',
                'help' => 'Bot username (without @) used to render https://t.me/<bot>?start=<token> deep links.',
            ],
            [
                'key' => 'telegram_webhook_secret',
                'type' => self::TYPE_STRING,
                'default' => '',
                'group' => 'Notifications',
                'label' => 'Telegram webhook secret',
                'help' => 'Random secret echoed back by Telegram in the X-Telegram-Bot-Api-Secret-Token header; the webhook controller verifies it.',
            ],
            [
                'key' => 'telegram_notify_completed',
                'type' => self::TYPE_BOOL,
                'default' => true,
                'group' => 'Notifications',
                'label' => 'Notify on run completed',
                'help' => 'Send a Telegram message when a run finishes without any task failures.',
            ],
            [
                'key' => 'telegram_notify_failed',
                'type' => self::TYPE_BOOL,
                'default' => true,
                'group' => 'Notifications',
                'label' => 'Notify on run failed',
                'help' => 'Send a Telegram message when a run finalises with at least one failed task, or when a task fails outright.',
            ],
            [
                'key' => 'telegram_notify_paused',
                'type' => self::TYPE_BOOL,
                'default' => true,
                'group' => 'Notifications',
                'label' => 'Notify on run paused',
                'help' => 'Send a Telegram message when a run pauses awaiting clarification.',
            ],
        ];
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function grouped(): array
    {
        $groups = [];
        foreach (self::all() as $entry) {
            $groups[$entry['group']][] = $entry;
        }

        return $groups;
    }

    public static function keys(): array
    {
        return array_map(static fn (array $e) => $e['key'], self::all());
    }

    public static function find(string $key): ?array
    {
        foreach (self::all() as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }
}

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
    public const TYPE_BOOL   = 'bool';
    public const TYPE_INT    = 'int';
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
                'key'     => 'logging_enabled',
                'type'    => self::TYPE_BOOL,
                'default' => true,
                'group'   => 'Logging',
                'label'   => 'Logging enabled',
                'help'    => 'Master switch for the orchestration log. When off, no agent activity rows are written.',
            ],
            [
                'key'     => 'log_output_max',
                'type'    => self::TYPE_INT,
                'default' => 4000,
                'group'   => 'Logging',
                'label'   => 'Max output length in logs',
                'help'    => 'Agent output longer than this many characters is truncated in the log entry.',
                'min'     => 0,
            ],

            // Workers
            [
                'key'     => 'job_timeout',
                'type'    => self::TYPE_INT,
                'default' => 1800,
                'group'   => 'Workers',
                'label'   => 'Worker job timeout (seconds)',
                'help'    => 'How long a queued RunAgentTask job is allowed to run before the queue worker kills it.',
                'min'     => 30,
            ],
            [
                'key'     => 'poll_interval',
                'type'    => self::TYPE_INT,
                'default' => 5,
                'group'   => 'Workers',
                'label'   => 'Tracker poll interval (seconds)',
                'help'    => 'Default delay between tracker polls for the ai:task-poll command.',
                'min'     => 1,
            ],

            // Tracker statuses
            [
                'key'     => 'status_in_progress',
                'type'    => self::TYPE_STRING,
                'default' => 'In Progress',
                'group'   => 'Tracker statuses',
                'label'   => '"In Progress" status name',
                'help'    => 'Status the orchestrator transitions a ticket to when an agent picks it up.',
            ],
            [
                'key'     => 'status_review',
                'type'    => self::TYPE_STRING,
                'default' => 'Review',
                'group'   => 'Tracker statuses',
                'label'   => '"Review" status name',
                'help'    => 'Status the finaliser transitions a ticket to once the run completes (PR opened).',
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
            if ($entry['key'] === $key) return $entry;
        }
        return null;
    }
}

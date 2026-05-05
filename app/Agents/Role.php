<?php

declare(strict_types=1);

namespace App\Agents;

/**
 * Canonical list of agent roles. Used everywhere a role identifier is
 * needed — config keys, plan items, agent factory lookups — so we never
 * pass freeform strings around.
 *
 * Adding a role: append a case here, register a config block in
 * config/agents.php under the same string value.
 */
enum Role: string
{
    case ProjectManager = 'pm';
    case Backend        = 'backend';
    case Frontend       = 'frontend';
    case Qa             = 'qa';
    case Security       = 'security';

    /**
     * Roles that the PM is allowed to assign work to. The PM itself is
     * excluded — it doesn't dispatch subtasks to itself.
     */
    public static function plannableRoles(): array
    {
        return [
            self::Backend,
            self::Frontend,
            self::Qa,
            self::Security,
        ];
    }

    public static function plannableValues(): array
    {
        return array_map(static fn (self $r): string => $r->value, self::plannableRoles());
    }

    /**
     * Short role tag used to prefix comments the agent posts to the
     * tracker (e.g. clarification requests). Visible to humans on Jira/etc.
     */
    public function commentPrefix(): string
    {
        return match ($this) {
            self::ProjectManager => '[PM]',
            self::Backend        => '[BE]',
            self::Frontend       => '[FE]',
            self::Qa             => '[QA]',
            self::Security       => '[SEC]',
        };
    }
}

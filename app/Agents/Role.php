<?php

declare(strict_types=1);

namespace App\Agents;

use App\Agents\Roles\CyberSecurityEngineerAgent;
use App\Agents\Roles\ProjectManagerAgent;

/**
 * Canonical list of agent roles. Used everywhere a role identifier is
 * needed.
 *
 * Adding a role: append a case here. If the role has a dedicated agent
 * subclass (structured output, custom planning, …), wire it in
 * defaultClass() so new agents pick the right class automatically.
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

    /**
     * The dedicated Agent subclass for this role, or null when the
     * plain base Agent is enough. Used as the fallback when an
     * agent's `class_override` column is blank, and exposed to the
     * admin form so the field auto-fills on role change.
     */
    public function defaultClass(): ?string
    {
        return match ($this) {
            self::ProjectManager => ProjectManagerAgent::class,
            self::Security       => CyberSecurityEngineerAgent::class,
            default              => null,
        };
    }

    /**
     * @return array<string, string|null> role value => default FQCN (or null)
     */
    public static function defaultClassMap(): array
    {
        $out = [];
        foreach (self::cases() as $case) {
            $out[$case->value] = $case->defaultClass();
        }
        return $out;
    }
}

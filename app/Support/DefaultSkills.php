<?php

declare(strict_types=1);

namespace App\Support;

use App\Agents\Role;
use RuntimeException;

/**
 * Loads the bundled default skill prompts from database/seeds/skills/.
 * These are the system prompts that ship with ai-team for the standard
 * roles — used by the bootstrap command and the "create defaults"
 * action in the admin UI.
 */
final class DefaultSkills
{
    private const FILES = [
        'pm'       => 'project-manager.md',
        'backend'  => 'backend-engineer.md',
        'frontend' => 'frontend-engineer.md',
        'qa'       => 'qa-engineer.md',
        'security' => 'cyber-security-engineer.md',
    ];

    public static function loadFor(Role $role): ?string
    {
        $file = self::FILES[$role->value] ?? null;
        if ($file === null) return null;

        $path = base_path('database/seeds/skills/' . $file);
        if (! is_file($path)) {
            throw new RuntimeException("Default skill file missing: {$path}");
        }

        $content = (string) file_get_contents($path);
        if (preg_match('/^---\s*\n.*?\n---\s*\n(.*)$/s', $content, $m) === 1) {
            return trim($m[1]);
        }
        return trim($content);
    }

    /**
     * @return array<string, string> role value => skill body
     */
    public static function all(): array
    {
        $out = [];
        foreach (self::FILES as $roleValue => $_file) {
            $role = Role::from($roleValue);
            $body = self::loadFor($role);
            if ($body !== null) {
                $out[$roleValue] = $body;
            }
        }
        return $out;
    }
}

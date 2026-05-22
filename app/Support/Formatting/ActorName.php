<?php

declare(strict_types=1);

namespace App\Support\Formatting;

/**
 * Maps an internal role code (or a missing/empty value) to the full,
 * human-readable name used in every user-facing message.
 *
 * Any missing, empty, dash, or null actor becomes the team brand
 * ("Coforge") so log rows never display "System" or a bare role code.
 */
final class ActorName
{
    public const BRAND = 'Coforge';

    /** @var array<string,string> */
    private const ROLES = [
        'pm' => 'Project Manager',
        'backend' => 'Backend Engineer',
        'frontend' => 'Frontend Engineer',
        'qa' => 'QA Engineer',
        'security' => 'Security Engineer',
    ];

    public static function format(mixed $role): string
    {
        if (! is_string($role)) {
            return self::BRAND;
        }

        $key = strtolower(trim($role));
        if ($key === '' || $key === '-' || $key === 'system') {
            return self::BRAND;
        }

        return self::ROLES[$key] ?? self::BRAND;
    }

    /**
     * Same as format(), but exposed so the activity-log formatter can
     * weave a role name (or the brand) into a sentence without having
     * to know the role table.
     */
    public static function brand(mixed $role): string
    {
        return self::format($role);
    }
}

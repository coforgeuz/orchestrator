<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AiSetting;
use Throwable;

/**
 * Thin reader/writer over ai_settings KV. In-process cache prevents
 * hammering the DB on hot paths (logging gate, prompt timeouts). Falls
 * back to default when the table doesn't exist yet (pre-migration).
 */
final class Settings
{
    /** @var array<string, string|null> */
    private static array $cache = [];

    private static bool $loaded = false;

    public static function get(string $key, mixed $default = null): mixed
    {
        if (! self::$loaded) {
            self::load();
        }

        return self::$cache[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key, $default);
        if (is_bool($v)) {
            return $v;
        }
        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key, $default);
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        $v = self::get($key, $default);
        return is_string($v) ? $v : (string) $v;
    }

    public static function set(string $key, mixed $value): void
    {
        $stored = is_bool($value) ? ($value ? '1' : '0') : (is_array($value) ? json_encode($value) : (string) $value);
        AiSetting::updateOrCreate(['key' => $key], ['value' => $stored]);
        self::$cache[$key] = $stored;
    }

    public static function flush(): void
    {
        self::$cache = [];
        self::$loaded = false;
    }

    private static function load(): void
    {
        try {
            self::$cache = AiSetting::query()->pluck('value', 'key')->all();
        } catch (Throwable) {
            self::$cache = [];
        }
        self::$loaded = true;
    }
}

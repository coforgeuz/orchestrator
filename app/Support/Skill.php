<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Loads a Claude Code skill (.claude/skills/<name>/SKILL.md) and returns
 * the body — YAML frontmatter stripped — to use as an agent system prompt.
 *
 * Living here (rather than as a closure inline in config/agents.php) keeps
 * config files declarative and the loader unit-testable.
 */
final class Skill
{
    public static function load(string $name): string
    {
        $path = base_path(".claude/skills/{$name}/SKILL.md");
        if (! is_file($path)) {
            throw new RuntimeException("Agent skill file missing: {$path}");
        }

        $content = (string) file_get_contents($path);

        if (preg_match('/^---\s*\n.*?\n---\s*\n(.*)$/s', $content, $m) === 1) {
            return trim($m[1]);
        }

        return trim($content);
    }
}

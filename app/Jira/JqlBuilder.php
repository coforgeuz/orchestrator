<?php

declare(strict_types=1);

namespace App\Jira;

/**
 * Renders the JQL template from config by substituting {tokens}. Pulled out
 * of the client so the template is testable in isolation and the client
 * doesn't grow string-templating concerns.
 */
final class JqlBuilder
{
    public function build(string $template, array $tokens): string
    {
        $search = array_map(fn (string $k): string => '{' . $k . '}', array_keys($tokens));
        $replace = array_values($tokens);

        return str_replace($search, $replace, $template);
    }
}

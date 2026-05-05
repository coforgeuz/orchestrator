<?php

declare(strict_types=1);

namespace App\Jira;

/**
 * Flattens Atlassian Document Format (ADF) nodes into plain text. The
 * Jira REST API returns description and comment bodies as nested ADF JSON;
 * this collapses them into something an LLM prompt can consume.
 *
 * Stateless and dependency-free so it can be reused inside DTOs without
 * hauling in the container.
 */
final class AdfFlattener
{
    private const BLOCK_TYPES = [
        'paragraph',
        'heading',
        'listItem',
        'bulletList',
        'orderedList',
    ];

    public function toText(mixed $node): string
    {
        if ($node === null) {
            return '';
        }

        if (is_string($node)) {
            return $node;
        }

        if (is_array($node) && array_is_list($node)) {
            return implode('', array_map(fn ($n) => $this->toText($n), $node));
        }

        if (! is_array($node)) {
            return '';
        }

        if (($node['type'] ?? null) === 'text') {
            return (string) ($node['text'] ?? '');
        }

        $chunk = $this->toText($node['content'] ?? null);

        if (in_array($node['type'] ?? '', self::BLOCK_TYPES, true)) {
            $chunk .= "\n";
        }

        return $chunk;
    }
}

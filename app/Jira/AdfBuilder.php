<?php

declare(strict_types=1);

namespace App\Jira;

/**
 * Builds Atlassian Document Format (ADF) bodies from plain text. Used for
 * the JiraTracker comment endpoint, which requires ADF JSON: a single
 * text node holding the entire string would land as plain text in Jira
 * with URLs *not* hyperlinked, since ADF only renders a link when the
 * text node carries an explicit `link` mark.
 *
 * Behaviour:
 *   - Empty input → a single empty paragraph (Jira rejects an empty
 *     `content` array).
 *   - Newlines split the body into one paragraph per line, so multi-line
 *     comments render with the right visual breaks instead of all
 *     collapsing onto one line.
 *   - Inside each paragraph, http(s) URLs are split out into their own
 *     text node with a `link` mark so they render as clickable hyperlinks.
 *
 * Stateless and dependency-free.
 */
final class AdfBuilder
{
    /**
     * Match http/https URLs. Greedy on non-whitespace; trailing
     * punctuation (`).,;:!?>` and quotes) is stripped after the match so
     * "see https://x.test/y." doesn't turn the trailing period into part
     * of the link.
     */
    private const URL_REGEX = '~https?://[^\s<>"\']+~i';

    private const URL_TRAILING_PUNCT = ').,;:!?>"\'';

    /**
     * @return array{type: string, version: int, content: list<array<string, mixed>>}
     */
    public function fromText(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [''];

        $paragraphs = [];
        foreach ($lines as $line) {
            $paragraphs[] = [
                'type' => 'paragraph',
                'content' => $this->paragraphContent($line),
            ];
        }

        return [
            'type' => 'doc',
            'version' => 1,
            'content' => $paragraphs,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paragraphContent(string $line): array
    {
        // Jira rejects an empty `content` array on a paragraph, but a
        // paragraph with no children (omitting the key) is valid and
        // renders as a blank line — exactly what we want for separators.
        if ($line === '') {
            return [];
        }

        if (preg_match_all(self::URL_REGEX, $line, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return [['type' => 'text', 'text' => $line]];
        }

        $out = [];
        $cursor = 0;
        foreach ($matches[0] as [$url, $offset]) {
            [$cleanUrl, $trailing] = $this->trimTrailingPunct($url);

            if ($offset > $cursor) {
                $out[] = ['type' => 'text', 'text' => substr($line, $cursor, $offset - $cursor)];
            }

            $out[] = [
                'type' => 'text',
                'text' => $cleanUrl,
                'marks' => [[
                    'type' => 'link',
                    'attrs' => ['href' => $cleanUrl],
                ]],
            ];

            if ($trailing !== '') {
                $out[] = ['type' => 'text', 'text' => $trailing];
            }

            $cursor = $offset + strlen($url);
        }

        if ($cursor < strlen($line)) {
            $out[] = ['type' => 'text', 'text' => substr($line, $cursor)];
        }

        return $out;
    }

    /**
     * @return array{0: string, 1: string} [clean_url, trailing_text]
     */
    private function trimTrailingPunct(string $url): array
    {
        $clean = rtrim($url, self::URL_TRAILING_PUNCT);
        $trailing = substr($url, strlen($clean));

        return [$clean, $trailing];
    }
}

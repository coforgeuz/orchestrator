<?php

declare(strict_types=1);

namespace App\AI;

/**
 * Parses claude's `--output-format stream-json --verbose` event stream.
 *
 * Each event is a single JSON object on its own line. Chunks delivered by
 * Symfony Process don't respect line boundaries, so we buffer until a
 * newline arrives, then dispatch each complete line.
 *
 * Two outputs:
 *  - feed() returns a human-readable rendering of newly-arrived events,
 *    suitable for the realtime UI panel (markdown-friendly text + a
 *    compact tool-call/result trace).
 *  - finalResult() returns the canonical text the orchestrator should
 *    treat as "the agent's response" — the `result.result` field if
 *    claude emitted a result event, otherwise the concatenation of
 *    assistant text fragments. Falls back to null when nothing useful
 *    showed up.
 */
final class ClaudeStreamJsonParser
{
    private string $buffer = '';

    private ?string $finalResult = null;

    /** @var list<string> */
    private array $assistantText = [];

    private int $sessionEvents = 0;

    public function feed(string $chunk): string
    {
        $this->buffer .= $chunk;
        $out = '';

        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 1);
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $out .= $this->renderLine($line);
        }

        return $out;
    }

    public function finalResult(): ?string
    {
        if ($this->finalResult !== null && $this->finalResult !== '') {
            return $this->finalResult;
        }
        if ($this->assistantText !== []) {
            return implode('', $this->assistantText);
        }

        return null;
    }

    private function renderLine(string $line): string
    {
        $obj = json_decode($line, true);
        if (! is_array($obj)) {
            // Non-JSON line — claude shouldn't emit any in stream mode, but
            // pass it through verbatim so weirdness is at least visible.
            return $line."\n";
        }

        $type = (string) ($obj['type'] ?? '');

        switch ($type) {
            case 'system':
                $this->sessionEvents++;
                $sub = (string) ($obj['subtype'] ?? '');

                return "[system] {$sub}\n";

            case 'assistant':
                return $this->renderAssistant($obj);

            case 'user':
                return $this->renderToolResult($obj);

            case 'result':
                $this->finalResult = (string) ($obj['result'] ?? '');
                $isError = (bool) ($obj['is_error'] ?? false);

                return $isError ? "[error] run failed\n" : "[done]\n";

            default:
                return '';
        }
    }

    /** @param array<string,mixed> $obj */
    private function renderAssistant(array $obj): string
    {
        $contents = (array) (data_get($obj, 'message.content', []));
        $out = '';

        foreach ($contents as $c) {
            $kind = (string) ($c['type'] ?? '');
            if ($kind === 'text') {
                $text = (string) ($c['text'] ?? '');
                if ($text === '') {
                    continue;
                }
                $this->assistantText[] = $text;
                $out .= $text;
                if (! str_ends_with($text, "\n")) {
                    $out .= "\n";
                }
            } elseif ($kind === 'tool_use') {
                $name = (string) ($c['name'] ?? 'tool');
                $input = $c['input'] ?? [];
                $preview = self::previewInput($input);
                $out .= "→ {$name}({$preview})\n";
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $obj */
    private function renderToolResult(array $obj): string
    {
        $contents = (array) (data_get($obj, 'message.content', []));
        $out = '';

        foreach ($contents as $c) {
            if (($c['type'] ?? '') !== 'tool_result') {
                continue;
            }
            $content = $c['content'] ?? '';
            $text = self::flattenToolContent($content);
            if ($text === '') {
                continue;
            }
            $text = self::truncate($text, 400);
            $out .= "← {$text}\n";
        }

        return $out;
    }

    /** @param mixed $input */
    private static function previewInput($input): string
    {
        if (is_string($input)) {
            return self::truncate($input, 200);
        }
        if (! is_array($input)) {
            return '';
        }
        $json = (string) json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::truncate($json, 200);
    }

    /** @param mixed $content */
    private static function flattenToolContent($content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (! is_array($content)) {
            return '';
        }
        $parts = [];
        foreach ($content as $part) {
            if (is_array($part)) {
                $parts[] = (string) ($part['text'] ?? '');
            } else {
                $parts[] = (string) $part;
            }
        }

        return implode("\n", array_filter($parts, static fn ($p): bool => $p !== ''));
    }

    private static function truncate(string $s, int $max): string
    {
        $s = preg_replace("/\s+/", ' ', $s) ?? $s;
        $s = trim($s);
        if (mb_strlen($s) <= $max) {
            return $s;
        }

        return mb_substr($s, 0, $max).'…';
    }
}

<?php

declare(strict_types=1);

use App\Jira\AdfFlattener;

beforeEach(function (): void {
    $this->adf = new AdfFlattener;
});

it('returns empty string for null input', function (): void {
    expect($this->adf->toText(null))->toBe('');
});

it('returns scalar strings as-is', function (): void {
    expect($this->adf->toText('hello'))->toBe('hello');
});

it('extracts text nodes', function (): void {
    expect($this->adf->toText(['type' => 'text', 'text' => 'hi']))->toBe('hi');
});

it('flattens a paragraph and appends a newline', function (): void {
    $node = [
        'type'    => 'paragraph',
        'content' => [['type' => 'text', 'text' => 'one']],
    ];

    expect($this->adf->toText($node))->toBe("one\n");
});

it('flattens a doc with mixed paragraphs and headings', function (): void {
    $node = [
        'type'    => 'doc',
        'content' => [
            ['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'Title']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body line']]],
        ],
    ];

    expect($this->adf->toText($node))->toBe("Title\nBody line\n");
});

it('preserves all text nodes from a nested bullet list', function (): void {
    $node = [
        'type'    => 'bulletList',
        'content' => [
            [
                'type'    => 'listItem',
                'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'first']]]],
            ],
            [
                'type'    => 'listItem',
                'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'second']]]],
            ],
        ],
    ];

    $output = $this->adf->toText($node);

    expect($output)->toContain('first');
    expect($output)->toContain('second');
});

it('produces non-empty output for a realistic comment body', function (): void {
    $node = [
        'type'    => 'doc',
        'version' => 1,
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Please change X to Y.']]],
        ],
    ];

    expect(trim($this->adf->toText($node)))->toBe('Please change X to Y.');
});

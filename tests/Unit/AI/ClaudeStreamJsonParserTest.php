<?php

declare(strict_types=1);

use App\AI\ClaudeStreamJsonParser;

function askUserQuestionLine(): string
{
    return (string) json_encode([
        'type' => 'assistant',
        'message' => ['content' => [[
            'type' => 'tool_use',
            'name' => 'AskUserQuestion',
            'input' => ['questions' => [
                ['question' => 'Which database should I use?', 'options' => [['label' => 'MySQL'], ['label' => 'Postgres']]],
                ['question' => 'Should auth be required?', 'options' => [['label' => 'Yes'], ['label' => 'No']]],
            ]],
        ]]],
    ]);
}

it('flags an AskUserQuestion tool call as a clarification request with its options', function (): void {
    $parser = new ClaudeStreamJsonParser;
    $parser->feed(askUserQuestionLine()."\n");

    expect($parser->clarificationRequested())
        ->toContain('Which database should I use?')
        ->toContain('options: MySQL, Postgres')
        ->toContain('Should auth be required?');
});

it('flags an ExitPlanMode tool call as a clarification request', function (): void {
    $line = (string) json_encode([
        'type' => 'assistant',
        'message' => ['content' => [[
            'type' => 'tool_use',
            'name' => 'ExitPlanMode',
            'input' => ['plan' => "Step 1: add migration\nStep 2: wire controller"],
        ]]],
    ]);

    $parser = new ClaudeStreamJsonParser;
    $parser->feed($line."\n");

    expect($parser->clarificationRequested())
        ->toContain('need your approval')
        ->toContain('Step 1: add migration');
});

it('does not flag ordinary tool calls as clarifications', function (): void {
    $line = (string) json_encode([
        'type' => 'assistant',
        'message' => ['content' => [[
            'type' => 'tool_use',
            'name' => 'Bash',
            'input' => ['command' => 'ls -la'],
        ]]],
    ]);

    $parser = new ClaudeStreamJsonParser;
    $parser->feed($line."\n");

    expect($parser->clarificationRequested())->toBeNull();
});

it('keeps the first clarification when several blocking tools fire', function (): void {
    $parser = new ClaudeStreamJsonParser;
    $parser->feed(askUserQuestionLine()."\n");
    $parser->feed(askUserQuestionLine()."\n");

    expect($parser->clarificationRequested())->toContain('Which database should I use?');
});

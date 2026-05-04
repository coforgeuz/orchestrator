<?php

declare(strict_types=1);

use App\Agents\PlanItem;
use App\Agents\Role;
use App\Agents\Roles\ProjectManagerAgent;
use Tests\Support\FakeLlmDriver;

function makePmAgent(string $response): ProjectManagerAgent
{
    $driver = new FakeLlmDriver(responses: [$response]);

    return new ProjectManagerAgent(
        role: Role::ProjectManager,
        systemPrompt: 'plan things',
        driver: $driver,
    );
}

it('parses a clean JSON plan into PlanItem objects', function (): void {
    $json = json_encode(['plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'do A'],
        ['id' => 'qa-1', 'role' => 'qa', 'title' => 'V', 'description' => 'verify', 'depends_on' => ['be-1']],
    ]]);

    $items = makePmAgent($json)->plan('payload');

    expect($items)->toHaveCount(2);
    expect($items[0])->toBeInstanceOf(PlanItem::class);
    expect($items[0]->id)->toBe('be-1');
    expect($items[1]->dependsOn)->toBe(['be-1']);
});

it('strips ```json fences before parsing', function (): void {
    $payload = "```json\n" . json_encode(['plan' => [
        ['id' => 'fe-1', 'role' => 'frontend', 'title' => 'B', 'description' => 'do B'],
    ]]) . "\n```";

    $items = makePmAgent($payload)->plan('p');

    expect($items)->toHaveCount(1);
    expect($items[0]->role)->toBe(Role::Frontend);
});

it('extracts JSON when wrapped in surrounding prose', function (): void {
    $payload = "Sure, here's the plan:\n" . json_encode(['plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'A'],
    ]]) . "\nHope this helps!";

    $items = makePmAgent($payload)->plan('p');

    expect($items)->toHaveCount(1);
});

it('throws when the model returns invalid JSON', function (): void {
    makePmAgent('this is not JSON at all')->plan('p');
})->throws(RuntimeException::class, 'did not return valid JSON');

it('throws when the plan is empty or missing', function (): void {
    makePmAgent('{"plan": []}')->plan('p');
})->throws(RuntimeException::class, 'empty or malformed plan');

it('propagates PlanItem validation errors', function (): void {
    $payload = json_encode(['plan' => [
        ['id' => 'x', 'role' => 'devops', 'title' => 'X', 'description' => 'x'],
    ]]);

    makePmAgent($payload)->plan('p');
})->throws(InvalidArgumentException::class, 'role');

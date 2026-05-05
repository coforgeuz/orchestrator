<?php

declare(strict_types=1);

use App\Agents\Outputs\PlanOutput;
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
    $json = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'do A'],
        ['id' => 'qa-1', 'role' => 'qa', 'title' => 'V', 'description' => 'verify', 'depends_on' => ['be-1']],
    ]]);

    $output = makePmAgent($json)->plan('payload');

    expect($output)->toBeInstanceOf(PlanOutput::class);
    expect($output->plan)->toHaveCount(2);
    expect($output->plan[0])->toBeInstanceOf(PlanItem::class);
    expect($output->plan[0]->id)->toBe('be-1');
    expect($output->plan[1]->dependsOn)->toBe(['be-1']);
});

it('strips ```json fences before parsing', function (): void {
    $payload = "```json\n" . json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'fe-1', 'role' => 'frontend', 'title' => 'B', 'description' => 'do B'],
    ]]) . "\n```";

    $output = makePmAgent($payload)->plan('p');

    expect($output->plan)->toHaveCount(1);
    expect($output->plan[0]->role)->toBe(Role::Frontend);
});

it('extracts JSON when wrapped in surrounding prose', function (): void {
    $payload = "Sure, here's the plan:\n" . json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'be-1', 'role' => 'backend', 'title' => 'A', 'description' => 'A'],
    ]]) . "\nHope this helps!";

    $output = makePmAgent($payload)->plan('p');

    expect($output->plan)->toHaveCount(1);
});

it('throws when the model returns invalid JSON', function (): void {
    makePmAgent('this is not JSON at all')->plan('p');
})->throws(RuntimeException::class, 'Agent output was not valid JSON');

it('throws when the plan is empty or missing', function (): void {
    makePmAgent('{"action": "plan", "plan": []}')->plan('p');
})->throws(InvalidArgumentException::class, "PM 'plan' must be a non-empty array");

it('propagates PlanItem validation errors', function (): void {
    $payload = json_encode(['action' => 'plan', 'plan' => [
        ['id' => 'x', 'role' => 'devops', 'title' => 'X', 'description' => 'x'],
    ]]);

    makePmAgent($payload)->plan('p');
})->throws(InvalidArgumentException::class, 'role');

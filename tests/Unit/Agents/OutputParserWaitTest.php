<?php

declare(strict_types=1);

use App\Agents\Outputs\OutputParser;
use App\Agents\Role;

it('parses needs_wait into needsWait + waitOnTaskId', function (): void {
    $json = json_encode([
        'action'           => 'needs_wait',
        'wait_on_task_id'  => 'be-1',
        'reason'           => 'Backend is still building the /todos endpoint.',
    ]);

    $out = (new OutputParser())->parse(Role::Frontend, $json);

    expect($out->needsWait)->toBeTrue()
        ->and($out->waitOnTaskId)->toBe('be-1')
        ->and($out->question)->toBe('Backend is still building the /todos endpoint.')
        ->and($out->needsClarification)->toBeFalse()
        ->and($out->needsDelegation)->toBeFalse();
});

it('rejects needs_wait without wait_on_task_id', function (): void {
    $json = json_encode([
        'action' => 'needs_wait',
        'reason' => 'just because',
    ]);

    (new OutputParser())->parse(Role::Frontend, $json);
})->throws(InvalidArgumentException::class, "missing required string field 'wait_on_task_id'");

it('rejects needs_wait without reason', function (): void {
    $json = json_encode([
        'action'          => 'needs_wait',
        'wait_on_task_id' => 'be-1',
    ]);

    (new OutputParser())->parse(Role::Frontend, $json);
})->throws(InvalidArgumentException::class, "missing required string field 'reason'");

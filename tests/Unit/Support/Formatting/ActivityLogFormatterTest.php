<?php

declare(strict_types=1);

use App\Support\Formatting\ActivityLogFormatter;

function formatActivity(string $action, array $context = [], ?string $previous = null, int $seed = 0): string
{
    return ActivityLogFormatter::format($action, $context, $previous, seed: $seed);
}

it('produces a first-person task.pickup line with no [ai-team] and no "System"', function (int $seed): void {
    $msg = formatActivity('task.pickup', seed: $seed);

    expect($msg)->not->toContain('[ai-team]')
        ->and($msg)->not->toContain('System')
        ->and($msg)->not->toContain('task.pickup')
        ->and(strlen($msg))->toBeGreaterThan(10);
})->with([0, 1, 2, 3, 7, 99]);

it('offers more than one wording for task.pickup across seeds', function (): void {
    $seen = [];
    for ($i = 0; $i < 8; $i++) {
        $seen[formatActivity('task.pickup', seed: $i)] = true;
    }
    expect(count($seen))->toBeGreaterThan(1);
});

it('writes task.transitioned variants per status', function (string $to, string $needle): void {
    $msg = formatActivity('task.transitioned', ['to_status' => $to], seed: 0);
    expect($msg)->toContain($needle)
        ->and($msg)->not->toContain('System');
})->with([
    'in progress' => ['In Progress', 'In Progress'],
    'done' => ['Done', 'Done'],
    'blocked' => ['Blocked', 'Blocked'],
]);

it('writes task.assigned in first person spoken by the assignee, not addressed to them', function (string $role): void {
    $msg = formatActivity('task.assigned', ['role' => $role], seed: 0);

    expect(strlen($msg))->toBeGreaterThan(10)
        ->and($msg)->not->toContain('your turn')
        ->and($msg)->not->toContain("you're up")
        ->and($msg)->not->toContain('on your plate')
        ->and($msg)->not->toContain('System');
})->with(['pm', 'backend', 'frontend', 'qa', 'security']);

it('task.assigned has multiple wordings per role', function (string $role): void {
    $seen = [];
    for ($i = 0; $i < 6; $i++) {
        $seen[formatActivity('task.assigned', ['role' => $role], seed: $i)] = true;
    }
    expect(count($seen))->toBeGreaterThan(1);
})->with(['pm', 'backend', 'frontend', 'qa', 'security']);

it('chooses a different pm.planning opener after task.assigned', function (): void {
    $following = formatActivity('pm.planning', ['role' => 'pm'], previous: 'task.assigned', seed: 0);
    $standalone = formatActivity('pm.planning', ['role' => 'pm'], seed: 0);

    expect($following)->not->toBe($standalone);
});

it('comment.posted differs between PM and other agents but stays first-person', function (): void {
    $pm = formatActivity('comment.posted', ['role' => 'pm'], seed: 0);
    $be = formatActivity('comment.posted', ['role' => 'backend'], seed: 0);

    expect($pm)->not->toBe($be)
        ->and($pm)->not->toContain('System')
        ->and($be)->not->toContain('System');
});

it('translates the service-account fallback into plain language', function (): void {
    $msg = formatActivity('jira_assign_falling_back_to_service_accountid', seed: 0);
    expect($msg)->toContain('shared team account')
        ->and($msg)->not->toContain('accountId')
        ->and($msg)->not->toContain('jira');
});

it('writes agent.completed copy in first person per role', function (string $role): void {
    $msg = formatActivity('agent.completed', ['role' => $role], seed: 0);

    expect($msg)->toStartWith('I')
        ->and($msg)->not->toContain('System')
        ->and($msg)->not->toContain('agent.completed');
})->with(['backend', 'frontend', 'qa', 'security', 'pm']);

it('falls back to a first-person sentence (no "<actor> update:" preamble) for unknown actions', function (): void {
    $msg = formatActivity('worktree.create.failed', ['role' => 'backend'], seed: 0);

    // The exact wording is intentionally not under test (fallback is generic),
    // but it must NOT contain "update:" or "System" or the raw action code.
    expect($msg)->not->toContain('update:')
        ->and($msg)->not->toContain('System')
        ->and($msg)->not->toContain('worktree.create.failed');
});

it('treats null/empty/dash actor as the team brand, never "System"', function (mixed $role): void {
    $msg = formatActivity('agent.weird.action', ['role' => $role], seed: 0);

    expect($msg)->not->toContain('System');
})->with([null, '', '   ', '-']);

it('returns the same string for the same seed on a varied action', function (): void {
    $a = formatActivity('task.pickup', seed: 42);
    $b = formatActivity('task.pickup', seed: 42);

    expect($a)->toBe($b);
});

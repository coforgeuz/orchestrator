<?php

declare(strict_types=1);

use App\Agents\Role;
use App\Support\Formatting\JiraCommentFormatter;

it('builds first-person pickup copy per role with no role tags or [ai-team]', function (Role $role): void {
    $body = JiraCommentFormatter::pickup($role);

    expect($body)->not->toContain('[ai-team]')
        ->and($body)->not->toContain('[PM]')
        ->and($body)->not->toContain('[BE]')
        ->and($body)->not->toContain('[FE]')
        ->and($body)->not->toContain('[QA]')
        ->and($body)->not->toContain('[SEC]')
        ->and($body)->not->toContain('In Progress')
        ->and($body)->not->toContain('System')
        ->and(strlen($body))->toBeGreaterThan(20);
})->with([Role::ProjectManager, Role::Backend, Role::Frontend, Role::Qa, Role::Security]);

it('produces multiple wordings for the same role on repeated calls', function (): void {
    $seen = [];
    for ($i = 0; $i < 30; $i++) {
        $seen[JiraCommentFormatter::pickup(Role::Backend)] = true;
    }
    // At least two distinct strings — variants are randomised.
    expect(count($seen))->toBeGreaterThan(1);
});

it('resume copy acknowledges the human reply', function (): void {
    $seen = [];
    for ($i = 0; $i < 20; $i++) {
        $seen[JiraCommentFormatter::resumeAfterClarification(Role::ProjectManager)] = true;
    }

    $bodies = array_keys($seen);
    expect(count($bodies))->toBeGreaterThan(0);
    foreach ($bodies as $body) {
        $lower = strtolower($body);
        expect(str_contains($lower, 'thank'))->toBeTrue();
    }
});

it('pmClarification uses an opener and a numbered list when multiple questions are present', function (): void {
    $question = "1) Which screen should this go on?\n2) Should it be visible to guests?\n3) Any deadline?";
    $body = JiraCommentFormatter::pmClarification($question);

    expect($body)->toContain('1) Which screen should this go on?')
        ->and($body)->toContain('2) Should it be visible to guests?')
        ->and($body)->toContain('3) Any deadline?')
        ->and($body)->not->toContain('[PM]')
        ->and($body)->not->toContain('subtask');
});

it('pmClarification asks inline when only one question', function (): void {
    $body = JiraCommentFormatter::pmClarification('Should this also support dark mode?');

    expect($body)->not->toContain("\n1) ")
        ->and($body)->toContain('Should this also support dark mode?');
});

it('caps clarification questions at three', function (): void {
    $body = JiraCommentFormatter::pmClarification("1) one?\n2) two?\n3) three?\n4) four?\n5) five?");

    expect($body)->toContain('3) three?')
        ->and($body)->not->toContain('four')
        ->and($body)->not->toContain('five');
});

it('workerClarification names the speaking role', function (): void {
    $body = JiraCommentFormatter::workerClarification(Role::Backend, 'Which database table should it write to?');

    expect($body)->toContain('Backend Engineer')
        ->and($body)->toContain('Which database table should it write to?')
        ->and($body)->not->toContain('subtask')
        ->and($body)->not->toContain('[BE]');
});

it('workerCompletion never leaks raw output, file paths, or role tags', function (Role $role): void {
    $body = JiraCommentFormatter::workerCompletion($role);

    expect($body)->not->toContain('[BE]')
        ->and($body)->not->toContain('[FE]')
        ->and($body)->not->toContain('[QA]')
        ->and($body)->not->toContain('[SEC]')
        ->and($body)->not->toContain('Subtask')
        ->and($body)->not->toContain('.php')
        ->and(strlen($body))->toBeGreaterThan(20);
})->with([Role::Backend, Role::Frontend, Role::Qa, Role::Security, Role::ProjectManager]);

it('workerCompletion yields varied wordings for the same role', function (): void {
    $seen = [];
    for ($i = 0; $i < 30; $i++) {
        $seen[JiraCommentFormatter::workerCompletion(Role::Qa)] = true;
    }
    expect(count($seen))->toBeGreaterThan(1);
});

it('finishedSummary mentions the review status and a single PR url inline', function (): void {
    $body = JiraCommentFormatter::finishedSummary('ABC-1', 'Review', ['https://github.com/x/y/pull/42']);

    expect($body)->toContain('Review')
        ->and($body)->toContain('https://github.com/x/y/pull/42')
        ->and($body)->not->toContain("\n- ");
});

it('finishedSummary joins multiple PRs inline without bullets', function (): void {
    $body = JiraCommentFormatter::finishedSummary('ABC-1', 'Review', [
        'https://github.com/x/y/pull/1',
        'https://github.com/x/y/pull/2',
        'https://github.com/x/y/pull/3',
    ]);

    expect($body)->toContain('https://github.com/x/y/pull/1')
        ->and($body)->toContain('https://github.com/x/y/pull/2')
        ->and($body)->toContain('and https://github.com/x/y/pull/3')
        ->and($body)->not->toContain("\n- ");
});

it('finishedSummary omits the PR sentence when no PRs were opened', function (): void {
    $body = JiraCommentFormatter::finishedSummary('ABC-1', 'Review', []);

    expect($body)->not->toContain('pull request');
});

it('assigneeCleared returns a one-sentence plain-language note', function (): void {
    $body = JiraCommentFormatter::assigneeCleared();
    expect($body)->not->toContain('[ai-team]')
        ->and($body)->not->toContain('System')
        ->and(strlen($body))->toBeGreaterThan(20);
});

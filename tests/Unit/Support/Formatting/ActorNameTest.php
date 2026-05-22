<?php

declare(strict_types=1);

use App\Support\Formatting\ActorName;

it('maps each role code to its full name', function (string $code, string $expected): void {
    expect(ActorName::format($code))->toBe($expected);
})->with([
    ['pm', 'Project Manager'],
    ['backend', 'Backend Engineer'],
    ['frontend', 'Frontend Engineer'],
    ['qa', 'QA Engineer'],
    ['security', 'Security Engineer'],
]);

it('falls back to the Coforge brand (never "System") for missing, empty, dash, or unknown actors', function (mixed $input): void {
    $name = ActorName::format($input);
    expect($name)->toBe('Coforge')
        ->and($name)->not->toBe('System');
})->with([null, '', '   ', '-', 'system', 'unknown', 123, true, ['x']]);

it('is case-insensitive', function (): void {
    expect(ActorName::format('PM'))->toBe('Project Manager')
        ->and(ActorName::format('Backend'))->toBe('Backend Engineer');
});

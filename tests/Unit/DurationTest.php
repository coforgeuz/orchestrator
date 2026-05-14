<?php

declare(strict_types=1);

use App\Support\Duration;
use Illuminate\Support\Carbon;

it('returns em-dash when the start is null', function (): void {
    expect(Duration::humanize(null))->toBe('—');
});

it('formats sub-minute durations as seconds', function (): void {
    $from = Carbon::create(2026, 1, 1, 12, 0, 0);
    $to = Carbon::create(2026, 1, 1, 12, 0, 42);
    expect(Duration::humanize($from, $to))->toBe('42s');
});

it('formats sub-hour durations as minutes + seconds', function (): void {
    $from = Carbon::create(2026, 1, 1, 12, 0, 0);
    $to = Carbon::create(2026, 1, 1, 12, 3, 15);
    expect(Duration::humanize($from, $to))->toBe('3m 15s');
});

it('formats hour-long durations as hours + minutes + seconds', function (): void {
    $from = Carbon::create(2026, 1, 1, 12, 0, 0);
    $to = Carbon::create(2026, 1, 1, 13, 5, 7);
    expect(Duration::humanize($from, $to))->toBe('1h 5m 7s');
});

it('clamps a negative interval to zero', function (): void {
    $from = Carbon::create(2026, 1, 1, 12, 0, 30);
    $to = Carbon::create(2026, 1, 1, 12, 0, 0);
    expect(Duration::humanize($from, $to))->toBe('0s');
});

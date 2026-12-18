<?php

declare(strict_types=1);

use App\Services\Run\Metrics\IntervalDetector;
use App\Services\Run\Metrics\StreamSummary;

it('detects alternating work laps with a wide enough pace spread', function (): void {
    // warmup, 3 fast reps alternating with slow recoveries, cooldown.
    $paces = [0 => 360.0, 1 => 240.0, 2 => 360.0, 3 => 240.0, 4 => 360.0, 5 => 240.0, 6 => 360.0];

    expect(IntervalDetector::detect($paces))->toBe([1, 3, 5]);
});

it('returns empty with fewer than 3 laps', function (): void {
    expect(IntervalDetector::detect([0 => 240.0, 1 => 360.0]))->toBe([]);
});

it('returns empty when the pace spread is under the 45 sec/km threshold', function (): void {
    $paces = [0 => 300.0, 1 => 310.0, 2 => 320.0, 3 => 305.0];

    expect(IntervalDetector::detect($paces))->toBe([]);
});

it('returns empty with fewer than 2 work laps', function (): void {
    // Only one lap sits at or below the midpoint.
    $paces = [0 => 600.0, 1 => 240.0, 2 => 610.0, 3 => 605.0];

    expect(IntervalDetector::detect($paces))->toBe([]);
});

it('returns empty when two work laps are adjacent', function (): void {
    $paces = [0 => 240.0, 1 => 245.0, 2 => 600.0];

    expect(IntervalDetector::detect($paces))->toBe([]);
});

it('reads lap paces from normalised lap rows, skipping unreadable laps', function (): void {
    $laps = [
        ['distance_m' => 1000, 'elapsed_sec' => 300],
        ['distance_m' => 400, 'elapsed_sec' => 180],
        ['distance_m' => 0, 'elapsed_sec' => 60],
        ['distance_m' => 1000, 'elapsed_sec' => null],
    ];

    expect(IntervalDetector::lapPaces($laps))->toBe([0 => 300.0, 1 => 450.0]);
});

it('reads no lap paces from a plain kilometre grid', function (): void {
    $laps = [
        ['distance_m' => 1000, 'elapsed_sec' => 300],
        ['distance_m' => 1000, 'elapsed_sec' => 420],
        ['distance_m' => 500, 'elapsed_sec' => 150],
    ];

    expect(IntervalDetector::lapPaces($laps))->toBe([]);
});

/**
 * @param  list<array{int, int}>  $shape  distance_m, elapsed_sec per lap
 * @return list<list<int>>
 */
function repsFromLaps(array $shape): array
{
    $rows = [];
    foreach ($shape as $i => [$distance, $elapsed]) {
        $rows[] = ['lap' => $i + 1, 'distance_m' => $distance, 'elapsed_sec' => $elapsed];
    }
    $laps = array_values(StreamSummary::fromArray(['laps' => $rows])->laps() ?? []);

    return IntervalDetector::reps(IntervalDetector::lapPaces($laps));
}

it('detects seven reps in a run with walking recoveries and a stub lap saved on stop', function (): void {
    $reps = repsFromLaps([
        [604, 256], [400, 122], [144, 120], [400, 120], [168, 120], [400, 118], [156, 120], [400, 119],
        [168, 120], [400, 122], [156, 120], [400, 128], [168, 120], [400, 129], [14, 5],
    ]);

    expect($reps)->toBe([[1], [3], [5], [7], [9], [11], [13]]);
});

it('detects reps recovered with a jog', function (): void {
    $reps = repsFromLaps([[1000, 420], [400, 100], [400, 160], [400, 100], [400, 160], [400, 100], [1000, 420]]);

    expect($reps)->toBe([[1], [3], [5]]);
});

it('merges a rep split by an extra lap press into one rep', function (): void {
    $reps = repsFromLaps([[1000, 420], [400, 100], [400, 180], [250, 62], [150, 38], [400, 180], [400, 100], [1000, 420]]);

    expect($reps)->toBe([[1], [3, 4], [6]]);
});

it('ignores a stub lap beside the last rep', function (): void {
    $reps = repsFromLaps([[1000, 420], [400, 100], [400, 180], [400, 100], [14, 5]]);

    expect($reps)->toBe([[1], [3]]);
});

it('finds no reps in an automatic kilometre grid', function (): void {
    expect(repsFromLaps([[1000, 300], [1000, 240], [1000, 420], [1000, 240], [600, 160]]))->toBe([]);
});

it('finds no reps in a steady run with one fast lap', function (): void {
    expect(repsFromLaps([[1200, 480], [1100, 440], [900, 300], [1300, 520], [1000, 400]]))->toBe([]);
});

it('finds no reps when every lap is within a fifth of the fastest', function (): void {
    expect(repsFromLaps([[1200, 420], [1100, 360], [900, 300], [1300, 456], [1000, 340]]))->toBe([]);
});

it('keeps detect as the flat list of rep laps', function (): void {
    expect(IntervalDetector::detect([0 => 600.0, 1 => 300.0, 2 => 310.0, 3 => 600.0, 4 => 300.0]))->toBe([1, 2, 4]);
});

it('drops tiny laps when reading stored laps', function (): void {
    $rows = [
        ['lap' => 1, 'distance_m' => 400, 'elapsed_sec' => 100],
        ['lap' => 2, 'distance_m' => 49, 'elapsed_sec' => 60],
        ['lap' => 3, 'distance_m' => 200, 'elapsed_sec' => 14],
        ['lap' => 4, 'distance_m' => 50, 'elapsed_sec' => 15],
    ];

    expect(StreamSummary::fromArray(['laps' => $rows])->laps())->toBe([$rows[0], $rows[3]]);
});

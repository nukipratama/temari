<?php

declare(strict_types=1);

use App\Services\Run\Plan\PacingStrategy;
use App\Services\Run\Plan\PlannedSplit;

/** @return list<int> */
function pacingTimes(int $distanceM, int $targetSec, int $position): array
{
    return array_map(fn (PlannedSplit $split): int => $split->timeSec, PacingStrategy::splits($distanceM, $targetSec, $position));
}

/** @return list<int> */
function pacingFullKmPaces(int $distanceM, int $targetSec, int $position): array
{
    $full = array_filter(PacingStrategy::splits($distanceM, $targetSec, $position), fn (PlannedSplit $split): bool => $split->distanceM === 1000);

    return array_values(array_map(fn (PlannedSplit $split): int => $split->paceSecPerKm, $full));
}

it('runs an even strategy at the same pace every km', function (): void {
    expect(pacingTimes(10_000, 3660, 0))->toBe(array_fill(0, 10, 366));
});

it('starts a new plan one step slower than even', function (): void {
    expect(PacingStrategy::DEFAULT_POSITION)->toBe(-1)
        ->and(pacingTimes(10_000, 3_660, PacingStrategy::DEFAULT_POSITION))->toBe([368, 367, 367, 367, 366, 366, 365, 365, 365, 364]);
});

it('sums to the target time exactly', function (int $distanceM, int $targetSec): void {
    foreach (range(-PacingStrategy::MAX_POSITION, PacingStrategy::MAX_POSITION) as $position) {
        expect(array_sum(pacingTimes($distanceM, $targetSec, $position)))->toBe($targetSec);
    }
})->with([
    '5K' => [5_000, 1_337],
    '10K trial' => [10_000, 3_660],
    'half' => [21_097, 6_543],
    'marathon' => [42_195, 14_399],
    'a km' => [1_000, 241],
    'a km and a half' => [1_500, 370],
    'two km' => [2_000, 500],
    'odd distance' => [7_300, 2_001],
]);

it('closes on the partial km a race distance leaves', function (): void {
    $splits = PacingStrategy::splits(21_097, 6_543, PacingStrategy::MAX_POSITION);
    $last = $splits[21];

    expect($splits)->toHaveCount(22)
        ->and($last->km)->toBe(22)
        ->and($last->distanceM)->toBe(97);
});

it('paces a partial last km from the ramp, not its rounded second', function (int $position): void {
    $splits = PacingStrategy::splits(21_097, 5_063, $position);
    $ramp = array_map(fn (PlannedSplit $split): int => $split->paceSecPerKm, $splits);
    $sorted = $ramp;
    if ($position < 0) {
        rsort($sorted);
    } else {
        sort($sorted);
    }

    expect($ramp)->toBe($sorted);
})->with([-PacingStrategy::MAX_POSITION, PacingStrategy::MAX_POSITION]);

it('paces an even partial last km at the even pace', function (): void {
    $splits = PacingStrategy::splits(21_097, 5_063, 0);

    expect($splits[21]->paceSecPerKm)->toBe(240);
});

it('paces every whole km at its own time', function (): void {
    foreach (PacingStrategy::splits(10_000, 3_663, 3) as $split) {
        expect($split->paceSecPerKm)->toBe($split->timeSec);
    }
});

it('folds a remainder under 50 m into the last km', function (int $distanceM, int $splitCount, int $lastM): void {
    $splits = PacingStrategy::splits($distanceM, 3_660, -PacingStrategy::MAX_POSITION);

    expect($splits)->toHaveCount($splitCount)
        ->and($splits[$splitCount - 1]->distanceM)->toBe($lastM)
        ->and(array_sum(array_map(fn (PlannedSplit $split): int => $split->timeSec, $splits)))->toBe(3_660);
})->with([
    'a metre over' => [10_001, 10, 1_001],
    'just under 50 m' => [10_049, 10, 1_049],
    'a 50 m partial' => [10_050, 11, 50],
]);

it('keeps the whole km along a negative ramp when the last km is folded', function (): void {
    $paces = pacingFullKmPaces(10_049, 3_660, -PacingStrategy::MAX_POSITION);
    $sorted = $paces;
    rsort($sorted);

    expect($paces)->toBe($sorted)
        ->and(PacingStrategy::splits(10_049, 3_660, -PacingStrategy::MAX_POSITION)[9]->paceSecPerKm)->toBeLessThanOrEqual($paces[8]);
});

it('lays a one-km race out as one split', function (): void {
    expect(PacingStrategy::splits(1_000, 241, -2))->toEqual([new PlannedSplit(1, 1_000, 241, 241)]);
});

it('starts slower and finishes faster below zero, the other way above it', function (): void {
    $negative = pacingFullKmPaces(10_000, 3_660, -PacingStrategy::MAX_POSITION);
    $positive = pacingFullKmPaces(10_000, 3_660, PacingStrategy::MAX_POSITION);

    expect($negative[0])->toBeGreaterThan($negative[9])
        ->and($positive[0])->toBeLessThan($positive[9])
        ->and($negative)->toBe(array_reverse($positive));
});

it('never steps pace against the ramp, even one step from even', function (int $position): void {
    $paces = pacingFullKmPaces(42_195, 14_399, $position);
    $ramp = $position < 0 ? array_reverse($paces) : $paces;
    $sorted = $ramp;
    sort($sorted);

    expect($ramp)->toBe($sorted);
})->with([-1, 1, -PacingStrategy::MAX_POSITION, PacingStrategy::MAX_POSITION]);

it('moves each half by one step of an even half per position', function (int $position): void {
    $times = pacingTimes(10_000, 3_660, $position);
    $firstHalf = array_sum(array_slice($times, 0, 5));
    $secondHalf = array_sum(array_slice($times, 5));
    $evenHalf = 1_830;

    expect(abs(($secondHalf - $firstHalf) - $position * PacingStrategy::STEP_PERCENT / 100 * $evenHalf))->toBeLessThanOrEqual(1.0);
})->with([-PacingStrategy::MAX_POSITION, -1, 1, PacingStrategy::MAX_POSITION]);

it('refuses a plan it cannot lay out', function (int $distanceM, int $targetSec, int $position): void {
    expect(fn (): array => PacingStrategy::splits($distanceM, $targetSec, $position))->toThrow(InvalidArgumentException::class);
})->with([
    'no distance' => [0, 3_660, 0],
    'no time' => [10_000, 0, 0],
    'past the slider' => [10_000, 3_660, PacingStrategy::MAX_POSITION + 1],
    'before the slider' => [10_000, 3_660, -PacingStrategy::MAX_POSITION - 1],
]);

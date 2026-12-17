<?php

declare(strict_types=1);

use App\Enums\PlanPhase;
use App\Services\Run\Plan\LongRunBuildUp;
use App\Services\Run\Plan\LongRunCap;

it('builds by at most 110% of the longest week so far, and stops at what the arc asks for', function (int $weeks, float $baselineKm, float $expected): void {
    expect(LongRunBuildUp::longestKm(array_fill(0, $weeks, PlanPhase::Build), array_fill(0, $weeks, 1.0), $baselineKm, new LongRunCap(20.0, 4.0), 5.5, null))->toBe($expected);
})->with([
    'one week' => [1, 12.0, 5.5],
    'three weeks' => [3, 12.0, 6.7],
    'reaches the target and holds' => [12, 12.0, 12.0],
    'already covered' => [3, 5.0, 5.0],
]);

it('does not let a lighter week undo the build', function (): void {
    expect(LongRunBuildUp::longestKm(array_fill(0, 4, PlanPhase::Build), [1.0, 1.0, 0.3, 1.0], 12.0, new LongRunCap(20.0, 4.0), 5.5, null))->toBe(6.7);
});

it('asks for nothing from an empty arc', function (): void {
    expect(LongRunBuildUp::longestKm([], [], 12.0, new LongRunCap(20.0, 4.0), 5.5, null))->toBe(0.0);
});

it('does not build through a recovery week, whose long run is cut below the cap', function (): void {
    expect(LongRunBuildUp::longestKm([PlanPhase::Build, PlanPhase::Deload, PlanPhase::Build], [1.0, 0.65, 1.0], 12.0, new LongRunCap(20.0, 4.0), 5.5, null))->toBe(6.1);
});

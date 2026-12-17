<?php

declare(strict_types=1);

use App\Services\Run\Plan\LongRunCap;

it('caps the long run alone when given a plain number, and passes a full one through', function (): void {
    $cap = new LongRunCap(20.0, 6.0);

    expect(LongRunCap::from(13.0))->toEqual(new LongRunCap(13.0, INF))
        ->and(LongRunCap::from($cap))->toBe($cap)
        ->and($cap->key())->not->toBe(new LongRunCap(20.0, 7.0)->key());
});

it('sizes the other days from the level, or from the long run itself up to half the week', function (float $baselineKm, float $levelKm, float $halfWeekKm, float $multiplier, float $expected): void {
    expect(new LongRunCap(20.0, $levelKm, $halfWeekKm)->shareBasisKm($baselineKm, $multiplier))->toBe($expected);
})->with([
    'a race pulls the long run past the level' => [10.0, 4.0, 4.5, 1.0, 4.5],
    'the level asks for more than half the week' => [16.0, 16.0, 15.0, 1.25, 20.0],
    'the long run fits in half the week' => [10.0, 9.0, 13.0, 1.0, 10.0],
    'the long run\'s own cap still binds' => [30.0, 30.0, 15.0, 1.0, 20.0],
    'a taper still cuts them when the race target is past half the week' => [16.0, 4.0, 10.0, 0.5, 5.0],
]);

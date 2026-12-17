<?php

declare(strict_types=1);

use App\Services\Run\Plan\LongRunCap;

it('caps the long run alone when given a plain number, and passes a full one through', function (): void {
    $cap = new LongRunCap(20.0, 6.0);

    expect(LongRunCap::from(13.0))->toEqual(new LongRunCap(13.0))
        ->and(LongRunCap::from($cap))->toBe($cap)
        ->and($cap->key())->not->toBe(new LongRunCap(20.0, 7.0)->key());
});

it('sizes the other days from their own baseline under their own cap, or from the one long run', function (LongRunCap $cap, float $multiplier, float $expected): void {
    expect($cap->shareBasisKm(10.0, $multiplier))->toBe($expected);
})->with([
    'a race pulls the long run past the other days' => [new LongRunCap(20.0, 4.0, 4.5), 1.0, 4.0],
    'their cap binds in a build week' => [new LongRunCap(20.0, 4.0, 4.5), 1.25, 4.5],
    'a taper week still cuts them' => [new LongRunCap(20.0, 4.0, 4.5), 0.5, 2.0],
    'one long run sizes the week' => [new LongRunCap(20.0), 1.25, 12.5],
    'the long run\'s cap bounds it' => [new LongRunCap(8.0), 1.0, 8.0],
]);

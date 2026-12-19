<?php

declare(strict_types=1);

use App\Services\Run\Plan\PlannedSplit;

it('reports a split with its pace per km', function (): void {
    expect(new PlannedSplit(22, 97, 30, 315)->toArray())->toBe([
        'km' => 22,
        'distance_m' => 97,
        'time_sec' => 30,
        'pace_sec_per_km' => 315,
        'pace_range' => ['fast_sec_per_km' => 309, 'slow_sec_per_km' => 321],
    ]);
});

it('gives each km a watch window around its own pace', function (): void {
    expect(new PlannedSplit(1, 1_000, 366, 366)->paceRange()->toArray())->toBe(['fast_sec_per_km' => 359, 'slow_sec_per_km' => 373]);
});

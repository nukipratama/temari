<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

/**
 * One km of a race's pacing plan, or the partial km that closes it, as
 * {@see PacingStrategy::splits()} lays it out; a km of any other length takes
 * its pace from the ramp, since a rounded second there moves it by up to ten.
 *
 * @phpstan-type SplitPayload array{km: int, distance_m: int, time_sec: int, pace_sec_per_km: int, pace_range: array{fast_sec_per_km: int, slow_sec_per_km: int}}
 */
final readonly class PlannedSplit
{
    public function __construct(
        public int $km,
        public int $distanceM,
        public int $timeSec,
        public int $paceSecPerKm,
    ) {
    }

    public function paceRange(): PaceRange
    {
        return PaceRange::around($this->paceSecPerKm, PacingStrategy::WINDOW_PERCENT);
    }

    /** @return SplitPayload */
    public function toArray(): array
    {
        return [
            'km' => $this->km,
            'distance_m' => $this->distanceM,
            'time_sec' => $this->timeSec,
            'pace_sec_per_km' => $this->paceSecPerKm,
            'pace_range' => $this->paceRange()->toArray(),
        ];
    }
}

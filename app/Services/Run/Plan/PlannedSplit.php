<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

/**
 * One km of a race's pacing plan, or the partial km that closes it, as
 * {@see PacingStrategy::splits()} lays it out.
 */
final readonly class PlannedSplit
{
    public function __construct(
        public int $km,
        public int $distanceM,
        public int $timeSec,
    ) {
    }

    public function paceSecPerKm(): int
    {
        return (int) round($this->timeSec / ($this->distanceM / 1000));
    }

    public function paceRange(): PaceRange
    {
        return PaceRange::around($this->paceSecPerKm(), PacingStrategy::WINDOW_PERCENT);
    }

    /** @return array{km: int, distance_m: int, time_sec: int, pace_sec_per_km: int} */
    public function toArray(): array
    {
        return [
            'km' => $this->km,
            'distance_m' => $this->distanceM,
            'time_sec' => $this->timeSec,
            'pace_sec_per_km' => $this->paceSecPerKm(),
        ];
    }
}

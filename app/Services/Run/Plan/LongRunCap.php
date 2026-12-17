<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

/**
 * What a week's long run is held to, and the long run its other days take
 * their share of. A race can pull the long run past half the athlete's week;
 * the other days are sized as if it could not. A plain float passed in its
 * place sizes the whole week from one long run. See
 * `docs/decisions/only-the-long-run-reaches-for-the-race-distance.md`.
 */
final readonly class LongRunCap
{
    public function __construct(
        public float $longKm,
        public ?float $otherDaysBaselineKm = null,
        public float $otherDaysCapKm = INF,
    ) {
    }

    public static function from(float|self $cap): self
    {
        return $cap instanceof self ? $cap : new self($cap);
    }

    public function key(): string
    {
        return "{$this->longKm}:{$this->otherDaysBaselineKm}:{$this->otherDaysCapKm}";
    }

    /** The long run the other days of a week at this multiplier take their share of. */
    public function shareBasisKm(float $longRunBaselineKm, float $volumeMultiplier): float
    {
        return min(($this->otherDaysBaselineKm ?? $longRunBaselineKm) * $volumeMultiplier, $this->longKm, $this->otherDaysCapKm);
    }
}

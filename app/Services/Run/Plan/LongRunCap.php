<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

/**
 * What a week's long run is held to, and the long run its other days take
 * their share of. A race can pull the long run past what the athlete's level
 * asks for; the other days stay at that level, or follow it up to half the
 * athlete's week when that is more. A plain float passed in its
 * place caps the long run and leaves the share to the baseline itself. See
 * `docs/decisions/only-the-long-run-reaches-for-the-race-distance.md`.
 */
final readonly class LongRunCap
{
    public function __construct(
        public float $longKm,
        public float $levelBaselineKm = INF,
        public float $halfWeekKm = 0.0,
    ) {
    }

    public static function from(float|self $cap): self
    {
        return $cap instanceof self ? $cap : new self($cap);
    }

    public function key(): string
    {
        return "{$this->longKm}:{$this->levelBaselineKm}:{$this->halfWeekKm}";
    }

    /** The long run the other days of a week at this multiplier take their share of. */
    public function shareBasisKm(float $longRunBaselineKm, float $volumeMultiplier): float
    {
        return min($this->longKm, max(
            min($longRunBaselineKm, $this->levelBaselineKm) * $volumeMultiplier,
            min(min($longRunBaselineKm, $this->halfWeekKm) * $volumeMultiplier, $this->halfWeekKm),
        ));
    }
}

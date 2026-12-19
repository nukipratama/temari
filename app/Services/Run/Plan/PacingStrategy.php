<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use InvalidArgumentException;

/**
 * Spreads a race's target time over its km on a linear pace ramp that starts
 * slower below position zero and faster above it, per
 * `docs/decisions/race-pacing-ramps-within-three-percent-of-even.md`.
 */
final class PacingStrategy
{
    public const float STEP_PERCENT = 0.5;

    public const int MAX_POSITION = 6;

    public const int DEFAULT_POSITION = -1;

    public const float WINDOW_PERCENT = 2.0;

    private const int KM_M = 1000;

    /** A shorter remainder joins the last km, since it is too brief to pace on a watch. */
    private const int MIN_PARTIAL_KM_M = 50;

    /** @return list<PlannedSplit> */
    public static function splits(int $distanceM, int $targetSec, int $position): array
    {
        if ($distanceM <= 0 || $targetSec <= 0 || abs($position) > self::MAX_POSITION) {
            throw new InvalidArgumentException("No pacing plan for {$distanceM} m in {$targetSec} s at position {$position}.");
        }

        $tilt = $position * self::STEP_PERCENT / 100;
        $boundaries = [];
        for ($boundary = self::KM_M; $boundary <= $distanceM - self::MIN_PARTIAL_KM_M; $boundary += self::KM_M) {
            $boundaries[] = $boundary;
        }
        $boundaries[] = $distanceM;

        $times = [];
        $exactTimes = [];
        $elapsed = 0;
        $exactElapsed = 0.0;
        foreach ($boundaries as $boundary) {
            $exactNext = $targetSec * self::elapsedShare($boundary / $distanceM, $tilt);
            $next = (int) round($exactNext);
            $times[] = $next - $elapsed;
            $exactTimes[] = $exactNext - $exactElapsed;
            $elapsed = $next;
            $exactElapsed = $exactNext;
        }

        $times = self::alongTheRamp($times, $distanceM % self::KM_M !== 0, $tilt);

        $splits = [];
        $start = 0;
        foreach ($boundaries as $index => $boundary) {
            $distance = $boundary - $start;
            $pace = $distance === self::KM_M ? $times[$index] : (int) round($exactTimes[$index] * self::KM_M / $distance);
            $splits[] = new PlannedSplit($index + 1, $distance, $times[$index], $pace);
            $start = $boundary;
        }

        return $splits;
    }

    /**
     * The share of the target time spent by a fraction of the distance, when
     * pace runs linearly from `1 - tilt` to `1 + tilt` times the even pace.
     */
    private static function elapsedShare(float $fraction, float $tilt): float
    {
        return $fraction * (1 - $tilt * (1 - $fraction));
    }

    /**
     * Rounding each km to a whole second can step pace against a gentle ramp
     * (367, 366, 367), so the whole km are sorted the way the ramp runs; a
     * last km of any other length keeps its place.
     *
     * @param  list<int>  $times
     * @return list<int>
     */
    private static function alongTheRamp(array $times, bool $lastKmIsOddLength, float $tilt): array
    {
        if ($tilt === 0.0 || count($times) < 2) {
            return $times;
        }

        $partial = $lastKmIsOddLength ? [array_pop($times)] : [];
        if ($tilt > 0) {
            sort($times);
        } else {
            rsort($times);
        }

        return [...$times, ...$partial];
    }
}

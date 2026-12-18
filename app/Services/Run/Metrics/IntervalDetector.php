<?php

declare(strict_types=1);

namespace App\Services\Run\Metrics;

use App\Services\Run\Ingest\KmSplitBuilder;

/**
 * Pure interval-detection heuristic, extracted from
 * {@see \App\Services\AI\Agent\Tools\LapsTool::reps()} so the periodizer and other session-structure
 * code can reuse it without going through the LLM tool layer.
 */
final class IntervalDetector
{
    /**
     * How far apart (sec/km) the quickest and slowest lap must sit before the
     * fast/slow alternation is read as deliberate. A rep sits a minute or more
     * off its recovery; anything tighter is ordinary drift over manual laps.
     */
    public const float REP_PACE_GAP_SEC = 45.0;

    /**
     * A lap is a rep when its pace is within this share of the fastest lap's pace.
     */
    public const float REP_WITHIN_FASTEST = 1.2;

    /**
     * Positions of every rep lap, flattened; empty unless {@see self::reps()} finds a structure.
     *
     * @param  array<int, float>  $paces  pace in sec/km, keyed by lap position
     * @return list<int>
     */
    public static function detect(array $paces): array
    {
        return array_merge(...self::reps($paces));
    }

    /**
     * The reps, each the lap positions it spans: laps within a fifth of the fastest pace, with
     * back-to-back laps merged into one rep. Empty when the laps are too few, too even, or show
     * fewer than two reps.
     *
     * @param  array<int, float>  $paces  pace in sec/km, keyed by lap position
     * @return list<list<int>>
     */
    public static function reps(array $paces): array
    {
        if (count($paces) < 3 || max($paces) - min($paces) < self::REP_PACE_GAP_SEC) {
            return [];
        }

        $limit = min($paces) * self::REP_WITHIN_FASTEST;
        $reps = [];
        foreach (array_keys(array_filter($paces, static fn (float $pace): bool => $pace <= $limit)) as $position) {
            $last = array_key_last($reps);
            if ($last !== null && end($reps[$last]) === $position - 1) {
                $reps[$last][] = $position;

                continue;
            }
            $reps[] = [$position];
        }

        return count($reps) < 2 ? [] : $reps;
    }

    /**
     * Each lap's pace, keyed by position; empty when the laps are just the
     * device's automatic kilometre grid.
     *
     * @param  array<int, array<string, mixed>>  $laps
     * @return array<int, float>
     */
    public static function lapPaces(array $laps): array
    {
        $distances = array_map(static fn (array $lap): float => is_numeric($lap['distance_m'] ?? null) ? (float) $lap['distance_m'] : 0.0, $laps);
        if (KmSplitBuilder::isPlainKmGrid(array_values($distances))) {
            return [];
        }

        $paces = [];
        foreach ($laps as $position => $lap) {
            $pace = PaceCalculator::secPerKm($distances[$position], is_numeric($lap['elapsed_sec'] ?? null) ? (float) $lap['elapsed_sec'] : null);
            if ($pace !== null) {
                $paces[$position] = $pace;
            }
        }

        return $paces;
    }
}

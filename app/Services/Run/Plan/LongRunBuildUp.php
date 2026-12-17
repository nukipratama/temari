<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\SessionType;

/**
 * How far an arc's long run can build when every week's is run as written and
 * none passes 110% of the longest before it.
 */
final class LongRunBuildUp
{
    /**
     * @param  list<float>  $multipliers  the arc's weekly volume multipliers, in order
     * @param  float  $progressionCapKm  {@see TrainingBaseline}'s `long_run_progression_cap_km` as the arc opens
     */
    public static function longestKm(array $multipliers, float $longRunBaselineKm, LongRunCap $cap, float $progressionCapKm, ?float $easyFloorKm): float
    {
        $longestKm = 0.0;
        foreach ($multipliers as $multiplier) {
            $longKm = SegmentGenerator::coreKmFor(SessionType::Long, 0, $longRunBaselineKm, $multiplier, $cap, longRunProgressionCapKm: $progressionCapKm, easyFloorKm: $easyFloorKm);
            $longestKm = max($longestKm, $longKm);
            $progressionCapKm = max($progressionCapKm, TrainingBaseline::progressionCapKm($longKm));
        }

        return $longestKm;
    }
}

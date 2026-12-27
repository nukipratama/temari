<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\RaceAmbitionState;
use App\Enums\RaceSupport;
use App\Enums\PrCategory;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use Illuminate\Support\Carbon;

final readonly class RaceAmbitionAssessor
{
    public const float ON_TRACK_WITHIN = 0.03;

    public const float AMBITIOUS_WITHIN = 0.06;

    private const int THRESHOLD_GOAL_MAX_SEC = 3_600;

    public function __construct(private VdotEstimator $vdotEstimator, private TrainingPaceCalculator $paceCalculator)
    {
    }

    public function assess(User $user, RaceGoal $race, ?Carbon $asOf = null): RaceAmbition
    {
        $distanceKm = $race->distance_m / 1000;
        $targetPace = (int) round($race->goal_time_sec / $distanceKm);
        $estimate = $this->vdotEstimator->estimate($user, $asOf);
        $supportedSec = $estimate !== null && RaceSupport::forDistance((float) $race->distance_m)->dedicatedPreparation()
            ? $this->vdotEstimator->raceTimeForVdot($estimate['vdot'], (float) $race->distance_m)
            : null;

        if ($estimate === null || $supportedSec === null) {
            return new RaceAmbition(RaceAmbitionState::Unknown, $race->goal_time_sec, $targetPace, null, null, null);
        }

        $supportedSec = (int) round($supportedSec);
        $gap = 1 - $race->goal_time_sec / $supportedSec;
        $evidenceM = $estimate['longest_source_m'] ?? $estimate['distance_m'] ?? PrCategory::tryFrom($estimate['source_category'])?->distanceMeters();
        $basisM = $estimate['distance_m'] ?? null;
        $state = match (true) {
            $evidenceM === null || $evidenceM < $race->distance_m / 2 => RaceAmbitionState::LowEvidence,
            $race->goal_time_sec >= self::steppingStoneTimeSec($supportedSec) => RaceAmbitionState::OnTrack,
            $gap <= self::AMBITIOUS_WITHIN => RaceAmbitionState::Ambitious,
            default => RaceAmbitionState::Unsupported,
        };
        $steppingStoneSec = in_array($state, [RaceAmbitionState::Ambitious, RaceAmbitionState::Unsupported], true) ? self::steppingStoneTimeSec($supportedSec) : null;

        return new RaceAmbition(
            $state,
            $race->goal_time_sec,
            $targetPace,
            $supportedSec,
            round($gap * 100, 1),
            $estimate['confidence'],
            $basisM === null ? null : ['distance_m' => $basisM, 'performed_on' => $estimate['set_at']->toDateString(), 'activity_id' => $estimate['source_activity_id'] ?? null],
            $steppingStoneSec,
            $steppingStoneSec === null ? null : $this->steppingStonePace($race, (int) round($steppingStoneSec / $distanceKm), $targetPace, $estimate),
        );
    }

    /**
     * Threshold is about the pace of an hour's race, so work for a shorter one never runs slower.
     *
     * @param  array{vdot: float, quality_vdot: float, ...}  $estimate
     */
    private function steppingStonePace(RaceGoal $race, int $steppingStonePace, int $targetPace, array $estimate): int
    {
        if ($race->goal_time_sec > self::THRESHOLD_GOAL_MAX_SEC) {
            return $steppingStonePace;
        }
        $threshold = $this->paceCalculator->fromVdot($estimate['vdot'], $estimate['quality_vdot'])['threshold'];

        return max($targetPace, min($steppingStonePace, $threshold));
    }

    /** The edge of on track: the supported time made faster by the on-track margin. */
    public static function steppingStoneTimeSec(int $supportedSec): int
    {
        return (int) round($supportedSec * (1 - self::ON_TRACK_WITHIN));
    }
}

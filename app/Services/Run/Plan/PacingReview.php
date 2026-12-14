<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\RunDistanceTimes;
use App\Services\Run\Metrics\StreamSummary;
use App\Support\Numeric;

/**
 * A race-day or time-trial-day run laid against its pacing plan, km by km from the run's start.
 *
 * @phpstan-type ReviewSplit array{km: int, distance_m: int, planned_sec: int, actual_sec: int}
 */
final class PacingReview
{
    /** A run this close to a planned km's end counts as having reached it. */
    private const int BOUNDARY_SLACK_M = 50;

    /**
     * The plan's position and each km it completed, or null when the run is not
     * a race or trial day's run within the distance tolerance, or has no splits.
     *
     * @return array{position: int, splits: list<ReviewSplit>}|null
     */
    public static function for(User $user, ActivityDetail $detail): ?array
    {
        $day = $detail->start_date_local?->toDateString();
        $runM = (float) ($detail->distance ?? 0);
        if ($day === null || $runM <= 0) {
            return null;
        }

        foreach (self::plansOn($user, $day) as [$distanceM, $targetSec, $position]) {
            if (abs($runM - $distanceM) / $distanceM > TimeTrial::DISTANCE_TOLERANCE) {
                continue;
            }
            $position ??= PacingStrategy::DEFAULT_POSITION;
            $splits = self::compare(PacingStrategy::splits($distanceM, $targetSec, $position), StreamSummary::fromArray($detail->streamSummary()));

            return $splits === [] ? null : ['position' => $position, 'splits' => $splits];
        }

        return null;
    }

    /**
     * Each planned km the run reached the end of and spent time on, with the seconds it took, scaled to the km's full length when reached through the slack.
     *
     * @param  list<PlannedSplit>  $plan
     * @return list<ReviewSplit>
     */
    public static function compare(array $plan, StreamSummary $summary): array
    {
        $rows = RunDistanceTimes::splitRows($summary);
        $review = [];
        $boundaryM = 0;
        $previous = 0.0;
        $previousSec = 0;
        foreach ($plan as $split) {
            $startM = $boundaryM;
            $boundaryM += $split->distanceM;
            $reached = self::reachedAt($rows, $boundaryM);
            if ($reached === null) {
                break;
            }
            [$runSec, $reachedM] = $reached;
            if ($reachedM <= $startM) {
                continue;
            }
            $elapsed = $previous + ($runSec - $previous) * $split->distanceM / ($reachedM - $startM);
            $elapsedSec = (int) round($elapsed);
            if ($elapsedSec === $previousSec) {
                continue;
            }
            $review[] = [
                'km' => $split->km,
                'distance_m' => $split->distanceM,
                'planned_sec' => $split->timeSec,
                'actual_sec' => $elapsedSec - $previousSec,
            ];
            $previous = $elapsed;
            $previousSec = $elapsedSec;
        }

        return $review;
    }

    /**
     * The race and trial plans of a day as distance, target time and stored position.
     *
     * @return list<array{0: int, 1: int, 2: int|null}>
     */
    private static function plansOn(User $user, string $day): array
    {
        $plans = [];
        foreach (RaceGoal::query()->where('user_id', $user->id)->whereDate('race_date', $day)->orderBy('id')->get() as $race) {
            $plans[] = [$race->distance_m, $race->goal_time_sec, $race->pacing_position];
        }

        $session = PlannedSession::query()->where('user_id', $user->id)->whereDate('date', $day)->first();
        $trial = $session instanceof PlannedSession ? TimeTrial::of($session) : null;
        if ($session instanceof PlannedSession && $trial instanceof TimeTrial && $trial->aimTimeSec !== null) {
            $plans[] = [$trial->distanceM, $trial->aimTimeSec, $session->pacing_position];
        }

        return $plans;
    }

    /**
     * Seconds from the run's start to a distance and the metres reached: the distance itself, interpolated within the split it falls in, or the run's whole time and length when it stops within the slack short of it; null when it stops further short.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: float, 1: float}|null
     */
    private static function reachedAt(array $rows, int $boundaryM): ?array
    {
        $coveredM = 0.0;
        $elapsed = 0.0;
        foreach ($rows as $row) {
            $distance = Numeric::float($row['distance_m'] ?? 0);
            $time = Numeric::float($row['elapsed_sec'] ?? 0);
            if ($distance <= 0 || $time <= 0) {
                continue;
            }
            if ($coveredM + $distance >= $boundaryM) {
                return [$elapsed + $time * (($boundaryM - $coveredM) / $distance), (float) $boundaryM];
            }
            $coveredM += $distance;
            $elapsed += $time;
        }

        return $coveredM >= $boundaryM - self::BOUNDARY_SLACK_M ? [$elapsed, $coveredM] : null;
    }
}

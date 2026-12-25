<?php

declare(strict_types=1);

namespace App\Services\Run\Story;

use App\Enums\SessionType;
use App\Enums\ComparisonMetric;
use App\Services\Run\Metrics\DistanceFormatter;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Services\Run\Plan\PlannedSessionTypes;

/**
 * Every comparison this class makes is between two runs of the same user.
 *
 * Two selections sit on the same rules. {@see findMatch} serves the run-detail
 * panel and prefers the *oldest* qualifying run, so the contrast reads as
 * progress. {@see bestMatch} serves the home-screen trend and prefers the
 * *most similar* run, so the deltas it feeds the verdict are not noise from a
 * poorly comparable pairing.
 *
 * Hard rules: same pace band, distance ±500m absolute, 21 to 365 days apart,
 * elevation within 15 m/km when both sides know it, matching planned session
 * types when both are known, and temperature within 3°C when both are known.
 */
class PastYouMatcher
{
    public const string BAND_RECOVERY = 'recovery';

    public const string BAND_EASY = 'easy';

    public const string BAND_THRESHOLD = 'threshold';

    private const float DISTANCE_TOLERANCE_M = 500.0;

    private const int TEMP_TOLERANCE_C = 3;

    public const int MIN_GAP_DAYS = 21;

    /**
     * Oldest a comparison run may be; a year keeps the contrast wide enough to feel like progress and
     * close enough to be theirs.
     */
    public const int MAX_GAP_DAYS = 365;

    /** A hilly run and a flat one at the same pace are not the same performance. */
    private const float ELEVATION_TOLERANCE_M_PER_KM = 15.0;

    public const float MIN_QUALITY_SCORE = 0.6;

    private const float WEIGHT_DISTANCE = 0.30;

    private const float WEIGHT_ELEVATION = 0.20;

    private const float WEIGHT_TIME_OF_DAY = 0.15;

    private const float WEIGHT_SEASON = 0.10;

    /** Pace-band edges in sec/km. */
    private const int RECOVERY_PACE_FLOOR_SEC = 450; // > 7:30/km

    private const int EASY_PACE_FLOOR_SEC = 390;     // > 6:30/km

    /**
     * @return array{
     *   past: ActivityDetail,
     *   pace_diff_sec: float,
     *   time_diff_sec: float,
     *   hr_diff_bpm: float|null,
     *   pace_change_pct: float,
     *   direction: string,
     *   days_ago: int,
     * }|null
     */
    public function findMatch(Activity $activity, ActivityDetail $detail): ?array
    {
        $startDate = $detail->start_date_local;
        $current = ComparableRun::fromRow([
            ...$detail->only([
                'activity_id',
                'distance',
                'elapsed_time',
                'average_heartrate',
                'total_elevation_gain',
                'weather_temp_c',
            ]),
            'start_date_local' => $startDate?->toDateTimeString(),
            'ingest_state' => $activity->ingest_state->value,
        ]);

        if (! $current instanceof ComparableRun || $startDate === null) {
            return null;
        }

        $currentPaceSec = $current->paceSecPerKm;
        $currentDistance = $current->distanceM;
        $band = $this->paceBand($currentPaceSec);
        $minDate = $startDate->copy()->subDays(self::MIN_GAP_DAYS)->endOfDay();
        $maxDate = $startDate->copy()->subDays(self::MAX_GAP_DAYS)->startOfDay();
        $distanceLo = $currentDistance - self::DISTANCE_TOLERANCE_M;
        $distanceHi = $currentDistance + self::DISTANCE_TOLERANCE_M;

        $paceExpr = '(activity_details.elapsed_time * 1000.0 / activity_details.distance)';

        $rows = Activity::analyzedJoinConstraint(
            ActivityDetail::query()->join('activities', 'activities.id', '=', 'activity_details.activity_id'),
        )
            ->where('activities.user_id', $activity->user_id)
            ->where('activities.id', '!=', $activity->id)
            ->where('activity_details.start_date_local', '<=', $minDate)
            ->where('activity_details.start_date_local', '>=', $maxDate)
            ->whereBetween('activity_details.distance', [$distanceLo, $distanceHi])
            ->whereNotNull('activity_details.start_date_local')
            ->whereNotNull('activity_details.elapsed_time')
            ->where('activity_details.elapsed_time', '>', 0)
            ->where('activity_details.distance', '>', 0)
            ->when(
                $band === self::BAND_RECOVERY,
                fn ($q) => $q->whereRaw("$paceExpr >= ?", [self::RECOVERY_PACE_FLOOR_SEC]),
            )
            ->when(
                $band === self::BAND_EASY,
                fn ($q) => $q
                    ->whereRaw("$paceExpr >= ?", [self::EASY_PACE_FLOOR_SEC])
                    ->whereRaw("$paceExpr < ?", [self::RECOVERY_PACE_FLOOR_SEC]),
            )
            ->when(
                $band === self::BAND_THRESHOLD,
                fn ($q) => $q->whereRaw("$paceExpr < ?", [self::EASY_PACE_FLOOR_SEC]),
            )
            ->orderBy('activity_details.start_date_local') // ASC — oldest first wins
            ->select([
                'activity_details.activity_id',
                'activity_details.start_date_local',
                'activity_details.distance',
                'activity_details.elapsed_time',
                'activity_details.average_heartrate',
                'activity_details.total_elevation_gain',
                'activity_details.weather_temp_c',
                'activities.ingest_state',
            ])
            ->toBase()
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $currentKm = $currentDistance / 1000;
        $candidates = array_values($rows->map(static function (object $row): ComparableRun {
            $candidate = ComparableRun::fromRow((array) $row);
            assert($candidate instanceof ComparableRun);

            return $candidate;
        })->all());

        foreach ($this->sameKindOfRuns($activity->user_id, $current, $candidates) as $candidate) {
            $past = ActivityDetail::query()->where('activity_id', $candidate->activityId)->firstOrFail();
            $pastPace = $candidate->paceSecPerKm;

            assert($past->start_date_local !== null);

            $paceDiffSec = $pastPace - $currentPaceSec;
            $roundedPaceDiffSec = round($paceDiffSec, 1);
            $hrDiffBpm = $this->hrDiffBpm($detail, $past);
            $metric = PastYouComparison::metricFor(
                (int) $detail->elapsed_time,
                (int) $past->elapsed_time,
                $detail->average_heartrate,
                $past->average_heartrate,
            );
            $changePct = PastYouComparison::changePctFor(
                $metric,
                $currentPaceSec,
                $pastPace,
                $detail->average_heartrate,
                $past->average_heartrate,
            );

            return [
                'past' => $past,
                'pace_diff_sec' => $roundedPaceDiffSec,
                'time_diff_sec' => round($paceDiffSec * $currentKm, 1),
                'hr_diff_bpm' => $hrDiffBpm,
                'pace_change_pct' => PastYouComparison::paceChangePctFor($currentPaceSec, $pastPace),
                'direction' => PastYouComparison::directionFor($metric, $changePct)->value,
                'days_ago' => (int) $past->start_date_local->copy()->startOfDay()
                    ->diffInDays($startDate->copy()->startOfDay()),
            ];
        }

        return null;
    }

    /**
     * Compact shape of {@see findMatch}: the comparison deltas plus a couple of descriptors of the
     * matched past run, without the full ActivityDetail model. A controller reads it directly to
     * render the fact line the UI shows next to the narration, never inside it.
     *
     * No signed number reaches a caller: `pace`/`time` carry an unsigned magnitude plus their own
     * `relation` (faster/slower/same), banded by the pace signal of {@see ComparisonMetric::Pace};
     * `hr` carries bpm plus higher/lower/same, where `same` means the gap rounds to the 0 bpm the card
     * would show. `direction` still travels alongside as the composite call, decided on efficiency
     * when heart rate allows.
     *
     * @return array{days_ago: int, pace: array{seconds_per_km: float, relation: string}, time: array{seconds: float, relation: string}, hr: array{bpm: float, relation: string}|null, direction: string, past_km: float, past_activity_id: int, past_name: string|null}|null
     */
    public function findMatchContext(Activity $activity, ActivityDetail $detail): ?array
    {
        $match = $this->findMatch($activity, $detail);
        if ($match === null) {
            return null;
        }

        $past = $match['past'];
        $paceDiffSec = $match['pace_diff_sec'];
        $hrDiffBpm = $match['hr_diff_bpm'];
        $paceRelation = PastYouComparison::paceRelation($match['pace_change_pct']);

        return [
            'days_ago' => $match['days_ago'],
            'pace' => ['seconds_per_km' => abs($paceDiffSec), 'relation' => $paceRelation],
            'time' => ['seconds' => abs($match['time_diff_sec']), 'relation' => $paceRelation],
            'hr' => $hrDiffBpm === null ? null : ['bpm' => abs($hrDiffBpm), 'relation' => self::hrRelation($hrDiffBpm)],
            'direction' => $match['direction'],
            'past_km' => DistanceFormatter::km((float) ($past->distance ?? 0)),
            'past_activity_id' => $past->activity_id,
            'past_name' => $past->name,
        ];
    }

    private static function hrRelation(float $hrDiffBpm): string
    {
        return match (true) {
            round($hrDiffBpm) >= 1.0 => 'higher',
            round($hrDiffBpm) <= -1.0 => 'lower',
            default => 'same',
        };
    }

    public function paceBand(float $secPerKm): string
    {
        return match (true) {
            $secPerKm >= self::RECOVERY_PACE_FLOOR_SEC => self::BAND_RECOVERY,
            $secPerKm >= self::EASY_PACE_FLOOR_SEC => self::BAND_EASY,
            default => self::BAND_THRESHOLD,
        };
    }

    /**
     * The most comparable run in $candidates, or null when none qualifies.
     * Ties break to the older run, keeping {@see findMatch}'s contrast bias.
     *
     * @param  list<ComparableRun>  $candidates
     */
    public function bestMatch(ComparableRun $current, array $candidates): ?PastYouComparison
    {
        $best = null;
        $bestScore = 0.0;

        foreach ($candidates as $candidate) {
            $score = $this->similarity($current, $candidate);
            if ($score === null || $score < self::MIN_QUALITY_SCORE) {
                continue;
            }

            if ($best === null
                || $score > $bestScore
                || ($score === $bestScore && $candidate->startedAt->lt($best->startedAt))) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return $best === null ? null : PastYouComparison::between($current, $best, $bestScore);
    }

    /**
     * Similarity score used to rank qualifying candidates, on a 0..1 scale; null when a hard rule
     * rejects the pairing. Neither pace nor heart rate is scored, since both are what the verdict
     * measures.
     */
    public function similarity(ComparableRun $current, ComparableRun $past): ?float
    {
        $daysApart = $past->daysBefore($current);
        if ($daysApart < self::MIN_GAP_DAYS || $daysApart > self::MAX_GAP_DAYS) {
            return null;
        }

        $distanceGap = abs($current->distanceM - $past->distanceM);
        if ($distanceGap > self::DISTANCE_TOLERANCE_M || ! $this->isSameKindOfRun($current, $past)) {
            return null;
        }

        $axes = [[self::WEIGHT_DISTANCE, 1.0 - $distanceGap / self::DISTANCE_TOLERANCE_M]];

        $currentElevation = $current->elevationPerKm();
        $pastElevation = $past->elevationPerKm();
        if ($currentElevation !== null && $pastElevation !== null) {
            $axes[] = [self::WEIGHT_ELEVATION, 1.0 - abs($currentElevation - $pastElevation) / self::ELEVATION_TOLERANCE_M_PER_KM];
        }

        $axes[] = [self::WEIGHT_TIME_OF_DAY, 1.0 - $this->timeOfDayGap($current, $past) / (12 * 60)];
        $axes[] = [self::WEIGHT_SEASON, 1.0 - $this->seasonGap($current, $past) / 6];

        $weighted = 0.0;
        $totalWeight = 0.0;
        foreach ($axes as [$weight, $score]) {
            $weighted += $weight * $score;
            $totalWeight += $weight;
        }

        return $weighted / $totalWeight;
    }

    /**
     * The hard rules that make a pace gap mean something, whatever the two runs' dates and distances.
     * A reading either run lacks never rejects the pair.
     */
    public function isSameKindOfRun(ComparableRun $current, ComparableRun $past): bool
    {
        $currentElevation = $current->elevationPerKm();
        $pastElevation = $past->elevationPerKm();

        return $this->paceBand($past->paceSecPerKm) === $this->paceBand($current->paceSecPerKm)
            && (! $current->plannedSessionType instanceof SessionType
                || ! $past->plannedSessionType instanceof SessionType
                || $current->plannedSessionType === $past->plannedSessionType)
            && $this->temperaturesMatch($current->weatherTempC, $past->weatherTempC)
            && ($currentElevation === null
                || $pastElevation === null
                || abs($currentElevation - $pastElevation) <= self::ELEVATION_TOLERANCE_M_PER_KM);
    }

    /**
     * The runs of `$pasts` that are {@see self::isSameKindOfRun()} as `$current` once each carries its
     * planned type, reading the plan only for the days every other rule lets through.
     *
     * @param  list<ComparableRun>  $pasts
     * @return list<ComparableRun>
     */
    public function sameKindOfRuns(int $userId, ComparableRun $current, array $pasts): array
    {
        $pasts = array_values(array_filter($pasts, fn (ComparableRun $past): bool => $this->isSameKindOfRun($current, $past)));
        if ($pasts === []) {
            return [];
        }

        $day = static fn (ComparableRun $run): string => $run->startedAt->toDateString();
        $types = PlannedSessionTypes::onDates($userId, array_map($day, [$current, ...$pasts]));
        $current = $current->withPlannedSessionType($types[$day($current)] ?? null);

        return array_values(array_filter(
            $pasts,
            fn (ComparableRun $past): bool => $this->isSameKindOfRun($current, $past->withPlannedSessionType($types[$day($past)] ?? null)),
        ));
    }

    /** Minutes apart on the clock, wrapping midnight, so 23:30 and 00:30 read as an hour. */
    private function timeOfDayGap(ComparableRun $current, ComparableRun $past): float
    {
        $gap = abs($current->minuteOfDay() - $past->minuteOfDay());

        return (float) min($gap, 24 * 60 - $gap);
    }

    /** Months apart on the calendar ring, the summary-safe stand-in for the temperature gate. */
    private function seasonGap(ComparableRun $current, ComparableRun $past): float
    {
        $gap = abs($current->month() - $past->month());

        return (float) min($gap, 12 - $gap);
    }

    private function temperaturesMatch(?int $current, ?int $past): bool
    {
        return $current === null || $past === null || abs($current - $past) <= self::TEMP_TOLERANCE_C;
    }

    private function hrDiffBpm(ActivityDetail $current, ActivityDetail $past): ?float
    {
        if ($current->average_heartrate === null || $past->average_heartrate === null) {
            return null;
        }

        return round((float) $current->average_heartrate - (float) $past->average_heartrate, 1);
    }
}

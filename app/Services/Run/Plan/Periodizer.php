<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\AdaptationReason;
use App\Enums\FallOffTilt;
use App\Enums\FeedbackSubject;
use App\Enums\IntentVerdict;
use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\PlannedSessionStatus;
use App\Enums\PrescriptionReason;
use App\Enums\SegmentKey;
use App\Enums\SessionType;
use App\Events\PlanSettled;
use App\Jobs\Run\FreezePeakWeekGoalJob;
use App\Models\Feedback;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\Season;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Orchestrates the deterministic periodizer: computes a phase schedule from
 * {@see PlanInputs} and writes {@see PlannedSession} rows today-forward.
 * Called weekly (`routes/console.php`) and on demand
 * ({@see \App\Http\Controllers\PlanController}).
 *
 * The database side is {@see PlanInputsGatherer}; {@see self::rowsFor()} is
 * the whole computation and touches neither.
 *
 * Invariants (see `docs/features/plan-periodizer.md`):
 * - The arc is counted from the {@see \App\Models\Season}'s own start, not from today, and only then
 *   sliced to the horizon. See `docs/decisions/the-arc-is-anchored-once.md`.
 * - Past dates (before `$today`) are never touched.
 * - Pinned rows are read first and never overwritten; the rest of each week is planned around them.
 * - A row already carrying a verdict is left alone, even inside the today-forward window.
 * - A mode switch (race set/cleared) only takes effect at the next call; the gatherer reads the
 *   current active race fresh.
 * - {@see PlanAdapter} can turn the current week into a real {@see PlanPhase::Deload} and resize every
 *   week's quality block; its verdict is recorded as a {@see PlanAdaptation} row, including the race
 *   season's volume floor when that deload takes the week below it.
 * - Deleting a row also deletes the `plan_day` {@see Feedback} rows filed against it, and today's row
 *   carries its recorded readiness clamp ({@see RestClampRecorder}) onto the row that replaces it.
 */
final readonly class Periodizer
{
    private const int REGENERATION_LOCK_SECONDS = 150;

    private const int REGENERATION_LOCK_WAIT_SECONDS = 30;

    public const int REQUEST_LOCK_WAIT_SECONDS = 2;

    /**
     * How many weeks ahead get materialized as rows. A race-oriented arc may
     * resolve to fewer weeks — it ends with race week, and nothing after race
     * day inside that week is trained; self-scaled mode always fills the full
     * horizon, since it has no natural end.
     */
    public const int HORIZON_WEEKS = 12;

    /** The usual weekly ramp guideline, matching the long run's 1.1x progression cap. */
    private const float RESUME_WEEKLY_GROWTH = 1.10;

    public const int DEADLOCK_ATTEMPTS = 3;

    /** The longest taper shown to help, 21 days (Wang 2023); a race moved later never tapers longer in one stretch. */
    private const int LONGEST_TAPER_WEEKS = 3;

    public function __construct(
        private PlanInputsGatherer $gatherer,
        private SeasonService $seasonService,
        private PlanChangeNotice $planChangeNotice,
    ) {
    }

    public function regenerate(
        User $user,
        ?Carbon $today = null,
        int $lockWaitSeconds = self::REGENERATION_LOCK_WAIT_SECONDS,
    ): void {
        $this->withRegenerationLock($user, function () use ($user, $today): void {
            $this->regenerateWithinLock($user, $today);
        }, $lockWaitSeconds);
        PlanSettled::dispatch($user->id);
    }

    public function regenerateWithinLock(User $user, ?Carbon $today = null): void
    {
        $this->persist($user, $this->gatherer->forUser($user, $today ?? Carbon::today(), growAnchor: true));
    }

    public function regenerateIfChanged(User $user, ?Carbon $today = null): bool
    {
        $changed = $this->withRegenerationLock($user, function () use ($user, $today): bool {
            $today ??= Carbon::today();
            $baseline = $this->planChangeNotice->baseline($user, $today);
            $changed = $this->reconcileOrPersist($user, $today);
            $this->planChangeNotice->announce($user, $baseline, $today);
            $this->planChangeNotice->announceWeek($user, $today, weekJustWritten: $baseline === null);

            return $changed;
        });
        PlanSettled::dispatch($user->id);

        return $changed;
    }

    private function reconcileOrPersist(User $user, Carbon $today): bool
    {
        $inputs = $this->gatherer->forUser($user, $today);
        $adaptation = PlanAdaptation::query()
            ->where('user_id', $user->id)
            ->where('week_start', $inputs->currentWeekStart()->toDateString())
            ->first();

        if ($adaptation !== null && self::adaptationMatches($adaptation, $inputs)) {
            return $this->reconcileCurrentWeekWorkload($inputs);
        }

        // Ingest reconciliation can only move safety in one direction inside
        // an open week. A newly healthy reading must not erase a deload or
        // restore quality that an earlier settled verdict removed.
        if ($adaptation !== null && self::wouldRelaxSafety($adaptation, $inputs)) {
            return $this->reconcileCurrentWeekWorkload($inputs);
        }

        $this->persist($user, $inputs);

        return true;
    }

    private function reconcileCurrentWeekWorkload(PlanInputs $inputs): bool
    {
        $rows = $this->rowsFor($inputs);

        return DB::transaction(function () use ($inputs, $rows): bool {
            $changed = false;
            $sessions = PlannedSession::query()
                ->where('user_id', $inputs->userId)
                ->whereBetween('date', [$inputs->today->toDateString(), $inputs->currentWeekStart()->addDays(6)->toDateString()])
                ->where('pinned', false)
                ->where('status', PlannedSessionStatus::Planned)
                ->lockForUpdate()
                ->get();
            foreach ($sessions as $session) {
                $row = $rows[$session->date->toDateString()] ?? null;
                if ($row === null || ! $session->session_type->isQuality()
                    || $row['prescribed_hard_minutes'] >= ($session->prescribed_hard_minutes ?? 0)) {
                    continue;
                }
                $session->update(array_intersect_key($row, array_flip([
                    'session_type', 'prescribed_hard_minutes', 'prescribed_pace_band',
                    'prescribed_pace_sec_per_km', 'prescription_reason', 'prescription_race_context', 'prescription_budget', 'hard_day_restorable', 'fall_off_tilt',
                ])));
                $changed = true;
            }

            return $changed;
        }, self::DEADLOCK_ATTEMPTS);
    }

    private static function adaptationMatches(PlanAdaptation $adaptation, PlanInputs $inputs): bool
    {
        return $adaptation->reason === $inputs->adaptation['reason']
            && $adaptation->deload === $inputs->adaptation['deload']
            && $adaptation->quality_delta === $inputs->adaptation['quality_delta']
            && $adaptation->adherence_pct === $inputs->adaptation['adherence_pct']
            && $adaptation->stimulus_adherence_pct === $inputs->adaptation['stimulus_adherence_pct']
            && $adaptation->increases_held === $inputs->increasesHeld;
    }

    private static function wouldRelaxSafety(PlanAdaptation $adaptation, PlanInputs $inputs): bool
    {
        return ($adaptation->deload && ! $inputs->adaptation['deload'])
            || ($adaptation->quality_delta < 0 && $inputs->adaptation['quality_delta'] >= 0);
    }

    /**
     * The plan itself: one row per calendar day across the horizon, keyed by
     * Y-m-d. Reads nothing and writes nothing — everything it needs is in
     * {@see PlanInputs}.
     *
     * @param  int  $horizonWeeks  how many weeks from the current one to plan
     * @return array<string, array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, fall_off_tilt: FallOffTilt|null, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}>
     */
    public function rowsFor(PlanInputs $inputs, int $horizonWeeks = self::HORIZON_WEEKS): array
    {
        $arcStart = $inputs->arcStart();
        $arc = $inputs->raceDate instanceof Carbon && $inputs->raceDistanceM !== null
            ? PhaseSchedule::forRace($arcStart, $inputs->raceDate, $inputs->raceDistanceM)
            // The season's own window, not a fresh horizon, so the arc
            // SeasonSummaryBuilder draws is the one the athlete trains.
            : PhaseSchedule::selfScaled($arcStart, max(1, (int) $arcStart->diffInWeeks($inputs->seasonEnd) + 1));

        $weeks = self::sliceFromCurrentWeek($arc, $arcStart, $inputs->currentWeekStart(), $inputs->adaptation['deload'], $inputs->isSelfScaled() || $inputs->increasesHeld, $inputs->recovery, $inputs->taperWeeksRun, $horizonWeeks);

        $rows = [];
        $fixedDates = $inputs->pinnedDates + $inputs->settledDates;
        $ceilingKm = $inputs->resumeTrailingMeanKm === null ? null : $inputs->resumeTrailingMeanKm * self::RESUME_WEEKLY_GROWTH;
        $buildQualityMinutes = $inputs->lastBuildQualityHardMinutes;
        $peakGoalPaceMinutes = $inputs->lastPeakGoalPaceHardMinutes;
        $longestKm = $inputs->longestRunSoFarKm;
        $lastFastFinishWeek = $inputs->lastFastFinishDate === null ? null : Carbon::parse($inputs->lastFastFinishDate)->startOfWeek(Carbon::MONDAY);
        $fastFinishFrom = self::fastFinishFrom($arc);
        $trials = new TimeTrialSchedule($inputs, array_values(array_map(
            static fn (array $week): string => $week['week_start']->toDateString(),
            array_filter($arc, static fn (array $week): bool => $week['phase'] === PlanPhase::Deload),
        )));
        $deferredDates = null;
        foreach ($weeks as $week) {
            $weekRows = WeekPlanBuilder::build(
                $week['week_start'],
                $week['phase'],
                $inputs->sessionsPerWeek,
                $fixedDates,
                $inputs->raceDistanceM,
                $inputs->isSelfScaled(),
                $inputs->today,
                $inputs->qualityDeltaFor($week['week_start']),
                $inputs->runDays,
                $inputs->longRunDay,
                $inputs->projectedRaceSeconds,
                $inputs->raceDate,
                $week['zone'],
                $inputs->twoRunQualityEligible,
                $inputs->fallOffTilt,
            );
            if ($ceilingKm !== null) {
                [$week['multiplier'], $ceilingKm] = self::boundResumedWeek($weekRows, $week['phase'], $week['multiplier'], $inputs, $ceilingKm);
            }
            $goalPace = GoalPaceWork::forWeek($inputs, $week['week_start'], $week['phase']);
            $fastFinish = $fastFinishFrom instanceof Carbon
                && in_array($week['phase'], [PlanPhase::Build, PlanPhase::Peak], true)
                && $week['zone'] === PhaseSchedule::ZONE_BLOCK
                && $week['week_start']->gte($fastFinishFrom)
                && ($lastFastFinishWeek === null || $lastFastFinishWeek->diffInWeeks($week['week_start']) >= FastFinishLongRun::MIN_WEEKS_APART)
                ? FastFinishLongRun::forWeek($inputs, $goalPace)
                : null;
            $trial = $trials->forWeek($week['week_start'], $week['phase']);
            $weekDeferral = [];
            $trialRows = $trial instanceof TimeTrial ? $this->withIntensityPrescriptions($weekRows, $week['multiplier'], $inputs, $week['week_start'], $rows, trial: $trial, buildQualityMinutes: $buildQualityMinutes, peakGoalPaceMinutes: $peakGoalPaceMinutes, fastFinish: $fastFinish, longestKm: $longestKm) : null;
            if ($trialRows !== null && array_any($trialRows, static fn (array $row): bool => TimeTrial::isTrial($row['prescription_race_context']))) {
                $weekRows = $trialRows;
                $trials->placedIn($week['week_start'], $trial->baseline);
                if ($deferredDates !== null && ! $trial->retry) {
                    foreach ($deferredDates as $date) {
                        $rows[$date] = [...$rows[$date], 'deferred_time_trial' => ['moved_to' => $week['week_start']->toDateString(), 'distance_m' => $trial->distanceM]];
                    }
                }
                $deferredDates = null;
            } else {
                $weekRows = $this->withIntensityPrescriptions($weekRows, $week['multiplier'], $inputs, $week['week_start'], $rows, $goalPace, buildQualityMinutes: $buildQualityMinutes, peakGoalPaceMinutes: $peakGoalPaceMinutes, fastFinish: $fastFinish, longestKm: $longestKm);
                if ($trial instanceof TimeTrial && ! $trial->retry && $deferredDates === null) {
                    $deferredDates = array_keys($weekRows);
                    $weekDeferral = ['deferred_time_trial' => ['moved_to' => null, 'distance_m' => $trial->distanceM]];
                }
            }
            if (array_any($weekRows, static fn (array $row): bool => $row['prescribed_hard_minutes'] > 0 && FastFinishLongRun::isFastFinish($row['prescription_race_context']))) {
                $lastFastFinishWeek = $week['week_start'];
            }
            $longKm = array_intersect_key(self::plannedKmByDate($weekRows, $week['multiplier'], $inputs), array_filter($weekRows, static fn (array $row): bool => $row['session_type'] === SessionType::Long));
            $longestKm = max([$longestKm, ...array_values($longKm)]);
            if ($week['phase'] === PlanPhase::Build) {
                $buildQualityMinutes = self::lastQualityMinutes($weekRows) ?? $buildQualityMinutes;
            }
            if ($week['phase'] === PlanPhase::Peak) {
                $peakGoalPaceMinutes = self::goalPaceMinutes($weekRows) ?? $peakGoalPaceMinutes;
            }
            foreach ($weekRows as $date => $row) {
                $rows[$date] = [...$row, 'volume_multiplier' => $week['multiplier'], 'fall_off_tilt' => $row['session_type'] === SessionType::Easy ? null : ($row['fall_off_tilt'] ?? null), ...$weekDeferral];
            }
        }

        return $rows;
    }

    /**
     * The first week a fast-finish long run may fall in: the second half of the
     * block's Build weeks, or its first Peak week when it has no Build.
     *
     * @param  list<array{week_start: Carbon, phase: PlanPhase, zone: string}>  $arc
     */
    private static function fastFinishFrom(array $arc): ?Carbon
    {
        $block = array_filter($arc, static fn (array $week): bool => $week['zone'] === PhaseSchedule::ZONE_BLOCK);
        $build = array_values(array_filter($block, static fn (array $week): bool => $week['phase'] === PlanPhase::Build));
        if ($build !== []) {
            return $build[intdiv(count($build), 2)]['week_start'];
        }

        return array_find($block, static fn (array $week): bool => $week['phase'] === PlanPhase::Peak)['week_start'] ?? null;
    }

    /**
     * The hard minutes of the week's latest quality session, a time trial aside.
     *
     * @param  array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescription_race_context: array<string, int|float|string>|null, ...}>  $weekRows
     */
    private static function lastQualityMinutes(array $weekRows): ?int
    {
        $quality = array_filter($weekRows, static fn (array $row): bool => in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true)
            && $row['prescribed_hard_minutes'] > 0
            && ! TimeTrial::isTrial($row['prescription_race_context']));
        ksort($quality);

        return $quality === [] ? null : array_last($quality)['prescribed_hard_minutes'];
    }

    /**
     * The hard minutes of the week's 5K-to-half goal-pace session.
     *
     * @param  array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescription_race_context: array<string, int|float|string>|null, ...}>  $weekRows
     */
    private static function goalPaceMinutes(array $weekRows): ?int
    {
        $row = array_find($weekRows, static fn (array $row): bool => $row['prescribed_hard_minutes'] > 0
            && in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true)
            && IntensityPrescriptionResolver::familyKeyForContext($row['session_type'], $row['prescription_race_context']) === 'goal_pace');

        return $row['prescribed_hard_minutes'] ?? null;
    }

    /**
     * Lowers a week resumed after a race revision to the volume ceiling, never raising it. Returns the
     * multiplier to use and the next week's ceiling, or a null ceiling once the arc's own value is reached.
     * A Deload under the ceiling keeps it, so the week after a recovery week cannot jump past it.
     *
     * @param array<string, array{session_type: SessionType, phase: PlanPhase, ...}> $weekRows
     * @return array{0: float, 1: float|null}
     */
    private static function boundResumedWeek(array $weekRows, PlanPhase $phase, float $multiplier, PlanInputs $inputs, float $ceilingKm): array
    {
        $weekKm = static fn (float $m): float => array_sum(self::plannedKmByDate($weekRows, $m, $inputs));
        if (array_any($weekRows, static fn (array $row): bool => $row['session_type'] === SessionType::Race)) {
            return [$multiplier, null];
        }
        if ($weekKm($multiplier) <= $ceilingKm) {
            return [$multiplier, $phase === PlanPhase::Deload ? $ceilingKm : null];
        }

        $low = 0.0;
        $high = $multiplier;
        for ($i = 0; $i < 30; $i++) {
            $middle = ($low + $high) / 2;
            if ($weekKm($middle) <= $ceilingKm) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return [$low, $weekKm($low) * self::RESUME_WEEKLY_GROWTH];
    }

    /**
     * @param array<string, array{session_type: SessionType, phase: PlanPhase, ...}> $rows
     * @param array<string, IntensityPrescription> $prescriptions
     * @return array<string, float>
     */
    private static function plannedKmByDate(array $rows, float $multiplier, PlanInputs $inputs, array $prescriptions = []): array
    {
        $easyDays = count(array_filter($rows, static fn (array $row): bool => $row['session_type'] === SessionType::Easy));
        $kmByDate = [];
        foreach ($rows as $date => $row) {
            $kmByDate[$date] = SegmentGenerator::coreKmFor(
                $row['session_type'],
                $easyDays,
                $inputs->longRunBaselineKm,
                $multiplier,
                $inputs->longRunCapKm,
                $inputs->raceDistanceM,
                $inputs->longRunProgressionCapKm,
                $row['fall_off_tilt'] ?? null,
                $prescriptions[$date] ?? null,
                $inputs->easyFloorKm,
                $row['phase'],
            );
        }

        return $kmByDate;
    }

    private function persist(User $user, PlanInputs $inputs): void
    {
        $inputs = $this->refundingUnneededBringBack($inputs);
        $rows = $this->rowsFor($inputs);

        DB::transaction(function () use ($user, $inputs, $rows): void {
            $reran = false;
            $current = $this->sessionsInHorizon($inputs);

            if ($this->containsNewFixedSession($inputs, $current)) {
                $inputs = $this->refundingUnneededBringBack($this->gatherer->forUser($user, $inputs->today));
                $rows = $this->rowsFor($inputs);
                $reran = true;
                $current = $this->sessionsInHorizon($inputs);
            }

            // Clear the full horizon's stale unpinned rows (not just the
            // freshly-computed weeks) so a shrinking horizon — e.g. a
            // self-scaled plan's far-future weeks after the user sets a
            // near-term race — doesn't leave orphaned rows from the old mode.
            $toDelete = $current->filter(
                fn (PlannedSession $session): bool =>
                ! $session->pinned && $session->status === PlannedSessionStatus::Planned
                    && ! isset($inputs->settledDates[$session->date->toDateString()]),
            );

            // Today's row may carry a readiness clamp {@see RestClampRecorder}
            // stamped earlier the same day. The athlete was already told about
            // it, and the clamp only ever subtracts — so it survives onto the
            // row that replaces it rather than vanishing with the delete.
            $carriedClamps = $toDelete
                ->filter(fn (PlannedSession $session): bool => $session->clamped_km !== null || $session->eased_pace_sec_per_km !== null)
                ->keyBy(fn (PlannedSession $session): string => $session->date->toDateString());
            $candidateIds = $toDelete->pluck('id');
            $carriedPacing = $toDelete
                ->filter(fn (PlannedSession $session): bool => TimeTrial::isTrial($session->prescription_race_context))
                ->mapWithKeys(fn (PlannedSession $session): array => [$session->date->toDateString() => $session->pacing_position])
                ->all();

            if ($candidateIds->isNotEmpty()) {
                PlannedSession::query()
                    ->whereIn('id', $candidateIds)
                    ->where('pinned', false)
                    ->where('status', PlannedSessionStatus::Planned)
                    ->delete();

                $remainingIds = PlannedSession::query()->whereIn('id', $candidateIds)->pluck('id');
                $deletedIds = $candidateIds->diff($remainingIds);

                Feedback::query()
                    ->where('subject_type', FeedbackSubject::PlanDay)
                    ->whereIn('subject_id', $deletedIds)
                    ->delete();
                PlannedSession::forgetCachedReads($inputs->userId);
            }

            $current = $this->sessionsInHorizon($inputs);
            if (! $reran && $this->containsNewFixedSession($inputs, $current)) {
                $inputs = $this->refundingUnneededBringBack($this->gatherer->forUser($user, $inputs->today));
                $rows = $this->rowsFor($inputs);
                $current = $this->sessionsInHorizon($inputs);
            }
            $currentByDate = $current->keyBy(fn (PlannedSession $session): string => $session->date->toDateString());
            $movedPacing = array_values(array_diff_key(
                $carriedPacing,
                array_filter($rows, static fn (array $row): bool => TimeTrial::isTrial($row['prescription_race_context'])),
            ));

            $inserts = [];
            foreach ($rows as $date => $row) {
                $existing = $currentByDate->get($date);
                if (isset($inputs->settledDates[$date])
                    || $existing?->pinned
                    || ($existing !== null && $existing->status !== PlannedSessionStatus::Planned)) {
                    continue;
                }

                $carriedClamp = $carriedClamps->get($date);
                $key = ['user_id' => $inputs->userId, 'date' => $date];
                $values = [
                    ...self::sessionValues($inputs, $row),
                    'clamped_km' => $carriedClamp?->clamped_km,
                    'eased_pace_sec_per_km' => $carriedClamp?->eased_pace_sec_per_km,
                    'readiness_assessment' => $carriedClamp?->readiness_assessment,
                    'pacing_position' => TimeTrial::isTrial($row['prescription_race_context'])
                        ? (array_key_exists($date, $carriedPacing) ? $carriedPacing[$date] : array_shift($movedPacing))
                        : null,
                ];

                if ($existing !== null) {
                    PlannedSession::query()->updateOrCreate($key, $values);

                    continue;
                }

                $session = new PlannedSession([...$key, ...$values]);
                $session->updateTimestamps();
                $inserts[] = $session->getAttributes();
            }

            if ($inserts !== []) {
                PlannedSession::query()->insert($inserts);
                PlannedSession::forgetCachedReads($inputs->userId);
            }

            $restorable = $this->restorableQuality($inputs, $rows);
            PlanAdaptation::query()->updateOrCreate(
                ['user_id' => $inputs->userId, 'week_start' => $inputs->currentWeekStart()->toDateString()],
                [
                    'reason' => $inputs->adaptation['reason'],
                    'deload' => $inputs->adaptation['deload'],
                    'quality_delta' => $inputs->adaptation['quality_delta'],
                    'adherence_pct' => $inputs->adaptation['adherence_pct'],
                    'stimulus_adherence_pct' => $inputs->adaptation['stimulus_adherence_pct'],
                    'volume_floor_km' => self::overriddenFloorKm($inputs, $rows),
                    'increases_held' => $inputs->increasesHeld,
                    'hard_cap_minutes' => $inputs->lockedHardCapMinutes ?? self::currentWeekHardCap($inputs, $rows),
                    'deferred_time_trial' => self::deferredTimeTrial($inputs, $rows),
                    'restorable_quality' => $restorable,
                    'dropped_quality' => $inputs->droppedQuality ?? $restorable,
                    'next_week_drop' => $this->nextWeekDrop($inputs, $rows),
                    ...($inputs->refundsOverride() ? ['override_kind' => null, 'override_date' => null, 'overridden_at' => null] : []),
                ],
            );

            $this->seasonService->recountPlannedGoals($user);
            if ($this->seasonService->awaitingPeakWeekTarget($user, $inputs->today) instanceof Season) {
                FreezePeakWeekGoalJob::dispatch($user->id)->afterCommit();
            }
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The columns of a freshly planned day.
     *
     * @param  array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, fall_off_tilt: FallOffTilt|null, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}  $row
     * @return array<string, mixed>
     */
    private static function sessionValues(PlanInputs $inputs, array $row): array
    {
        return [
            'phase' => $row['phase'],
            'session_type' => $row['session_type'],
            'volume_multiplier' => $row['volume_multiplier'],
            // Stamped on the row so race day still knows its own
            // distance once the goal behind it has been retired.
            'race_distance_m' => $row['session_type'] === SessionType::Race ? (int) $inputs->raceDistanceM : null,
            'prescribed_hard_minutes' => $row['prescribed_hard_minutes'],
            'prescribed_pace_band' => $row['prescribed_pace_band'],
            'prescribed_pace_sec_per_km' => $row['prescribed_pace_sec_per_km'],
            'prescription_reason' => $row['prescription_reason'],
            'prescription_race_context' => $row['prescription_race_context'],
            'prescription_budget' => $row['prescription_budget'] ?? null,
            'hard_day_restorable' => $row['hard_day_restorable'] ?? false,
            'fall_off_tilt' => $row['fall_off_tilt'],
            'pinned' => false,
            'status' => PlannedSessionStatus::Planned,
        ];
    }

    /**
     * The current week of these inputs as rows that are never saved, keyed by Y-m-d.
     *
     * @return array<string, PlannedSession>
     */
    public function weekSessions(PlanInputs $inputs): array
    {
        $sessions = [];
        foreach ($this->rowsFor($inputs, 1) as $date => $row) {
            $sessions[$date] = new ProjectedSession(['user_id' => $inputs->userId, 'date' => $date, ...self::sessionValues($inputs, $row)]);
        }

        return $sessions;
    }

    public function refundingUnneededBringBack(PlanInputs $inputs): PlanInputs
    {
        $date = $inputs->bringBackDate();
        if ($date === null || ! $inputs->restoredDayOpen) {
            return $inputs;
        }

        $refunded = $inputs->withBringBackRefunded();
        $kept = $this->rowsFor($inputs);
        $without = $this->rowsFor($refunded);
        $changed = array_any($kept, static fn (array $row, string $date): bool => ! isset($without[$date])
            || $row['session_type'] !== $without[$date]['session_type']
            || $row['prescribed_hard_minutes'] !== $without[$date]['prescribed_hard_minutes']);

        return isset($kept[$date]) && ! $changed ? $refunded : $inputs;
    }

    /** @param array<string, array{week_hard_cap_minutes?: int|null, ...}> $rows */
    private static function currentWeekHardCap(PlanInputs $inputs, array $rows): ?int
    {
        $weekEnd = $inputs->currentWeekStart()->addDays(6)->toDateString();
        $row = array_find($rows, static fn (array $row, string $date): bool => $date <= $weekEnd && isset($row['week_hard_cap_minutes']));

        return $row['week_hard_cap_minutes'] ?? null;
    }

    /**
     * The first day from today on that a ran-too-hard week's dropped quality session falls on when the
     * week is planned as written, with the type it would hold there.
     *
     * @param  array<string, array{session_type: SessionType, prescription_race_context: array<string, int|float|string>|null, ...}>  $rows
     * @return array{date: string, time_trial: bool, baseline?: bool, session_type: string}|null
     */
    public function restorableQuality(PlanInputs $inputs, array $rows): ?array
    {
        if ($inputs->adaptation['reason'] !== AdaptationReason::RanTooHard || $inputs->adaptation['quality_delta'] >= 0) {
            return null;
        }

        $restored = $inputs->qualityRestored ? $rows : $this->rowsFor($inputs->withQualityRestored(true));
        $dropped = $inputs->qualityRestored ? $this->rowsFor($inputs->withQualityRestored(false)) : $rows;
        $weekEnd = $inputs->currentWeekStart()->addDays(6)->toDateString();
        foreach ($restored as $date => $row) {
            if ($date > $weekEnd) {
                break;
            }
            if (QualityOverride::isWorkout($row['session_type']) && ! QualityOverride::isWorkout($dropped[$date]['session_type'] ?? SessionType::Rest)) {
                // MySQL's JSON key order, so an unchanged value reads clean on the next rebuild.
                return ['date' => $date, ...(TimeTrial::isBaseline($row['prescription_race_context']) ? ['baseline' => true] : []), 'time_trial' => TimeTrial::isTrial($row['prescription_race_context']), 'session_type' => $row['session_type']->value];
            }
        }

        return null;
    }

    /**
     * The quality session next week would lose if this week ends run too hard: the first
     * workout next week holds as planned that a ran-too-hard plan of it would not.
     *
     * @param  array<string, array{session_type: SessionType, prescription_race_context: array<string, int|float|string>|null, ...}>  $rows
     * @return array{date: string, session_type: string, time_trial: bool, baseline?: bool}|null
     */
    public function nextWeekDrop(PlanInputs $inputs, array $rows): ?array
    {
        $dropped = $this->rowsFor($inputs->withNextWeekQualityDropped());
        $nextWeekStart = $inputs->currentWeekStart()->addWeek()->toDateString();
        $nextWeekEnd = $inputs->currentWeekStart()->addWeek()->addDays(6)->toDateString();
        foreach ($rows as $date => $row) {
            if ($date < $nextWeekStart) {
                continue;
            }
            if ($date > $nextWeekEnd) {
                break;
            }
            if (QualityOverride::isWorkout($row['session_type']) && ! QualityOverride::isWorkout($dropped[$date]['session_type'] ?? SessionType::Rest)) {
                // MySQL's JSON key order, so an unchanged value reads clean on the next rebuild.
                return ['date' => $date, ...(TimeTrial::isBaseline($row['prescription_race_context']) ? ['baseline' => true] : []), 'time_trial' => TimeTrial::isTrial($row['prescription_race_context']), 'session_type' => $row['session_type']->value];
            }
        }

        return null;
    }

    /** A day of next week as the plan would hold it once this week's run-too-hard drop lands on Monday, or null for a day it leaves as it stands. */
    public function withNextWeekDropOn(PlanInputs $inputs, PlannedSession $day): ?PlannedSession
    {
        $row = $this->rowsFor($inputs->withNextWeekQualityDropped())[$day->date->toDateString()] ?? null;

        return $row === null ? null : (clone $day)->fill(self::sessionValues($inputs, $row));
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public function withRegenerationLock(
        User $user,
        Closure $callback,
        int $waitSeconds = self::REGENERATION_LOCK_WAIT_SECONDS,
        int $lockTtlSeconds = self::REGENERATION_LOCK_SECONDS,
    ): mixed {
        return Cache::lock("plan-reconciliation:{$user->id}", $lockTtlSeconds)
            ->block($waitSeconds, $callback);
    }

    /** @return Collection<int, PlannedSession> */
    private function sessionsInHorizon(PlanInputs $inputs): Collection
    {
        return PlannedSession::query()
            ->where('user_id', $inputs->userId)
            ->whereBetween('date', [$inputs->today->toDateString(), $inputs->horizonEnd()->toDateString()])
            ->orderBy('date')
            ->lockForUpdate()
            ->get([
                'id', 'date', 'pinned', 'status', 'session_type', 'prescribed_hard_minutes', 'prescribed_pace_band',
                'clamped_km', 'eased_pace_sec_per_km', 'readiness_assessment', 'prescribed_pace_sec_per_km', 'prescription_race_context', 'intent_evidence',
                'pacing_position', 'race_moved_ran_km',
            ]);
    }

    /** @param Collection<int, PlannedSession> $sessions */
    private function containsNewFixedSession(PlanInputs $inputs, Collection $sessions): bool
    {
        foreach ($sessions as $session) {
            $date = $session->date->toDateString();
            if (($session->pinned && ! isset($inputs->pinnedDates[$date]))
                || (($session->race_moved_ran_km !== null || $session->status !== PlannedSessionStatus::Planned) && ! isset($inputs->settledDates[$date]))) {
                return true;
            }

            $fixed = $inputs->fixedSessions[$date] ?? null;
            $stored = $session->status->isCredited()
                ? EffectiveSession::budgetProfileOf($session)
                : ['session_type' => $session->session_type, 'prescribed_hard_minutes' => $session->prescribed_hard_minutes, 'prescribed_pace_band' => $session->prescribed_pace_band];
            if ($fixed !== null && ($fixed['session_type'] !== $stored['session_type']
                || $fixed['prescribed_hard_minutes'] !== $stored['prescribed_hard_minutes']
                || $fixed['prescribed_pace_band'] !== $stored['prescribed_pace_band'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array{phase: PlanPhase, session_type: SessionType, ...}> $rows
     * @param array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, ...}> $priorRows
     * @return array<string, array{phase: PlanPhase, session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}>
     */
    private function withIntensityPrescriptions(array $rows, float $multiplier, PlanInputs $inputs, Carbon $weekStart, array $priorRows, ?GoalPaceWork $goalPace = null, ?TimeTrial $trial = null, ?int $buildQualityMinutes = null, ?int $peakGoalPaceMinutes = null, ?FastFinishLongRun $fastFinish = null, float $longestKm = 0.0): array
    {
        $workloadSessions = self::workloadSessions($inputs);
        $weekEnd = $weekStart->copy()->addDays(6)->toDateString();
        $unknownDemandingMinutes = array_any($workloadSessions, static fn (array $session, string $date): bool =>
            $date >= $weekStart->toDateString() && $date <= $weekEnd
            && array_key_exists('hard_minutes', $session) && $session['hard_minutes'] === null
            && self::isHardDay($session));
        $goalPaceDate = $goalPace?->replacedDate($rows);
        $resolve = function (string $date, ?int $hardMinutesAvailable = null) use ($rows, $inputs, $goalPace, $goalPaceDate, $buildQualityMinutes, $peakGoalPaceMinutes): IntensityPrescription {
            $row = $rows[$date];
            $work = $date === $goalPaceDate || ($row['session_type'] === SessionType::Long && $goalPace?->racesLongAtGoalPace() === true)
                ? $goalPace
                : null;
            $family = $work instanceof GoalPaceWork
                ? IntensityPrescriptionResolver::familyKeyForContext($row['session_type'], $work->context())
                : IntensityPrescriptionResolver::familyKey($row['session_type'], $inputs->raceDistanceM, $inputs->raceGoalTimeSec);
            $recent = $inputs->recentPrescriptions[$family] ?? null;
            $carried = $row['phase'] === PlanPhase::Peak
                && in_array($family, ['goal_pace', 'race_tempo'], true)
                && ($recent['verdict'] ?? null) !== IntentVerdict::TooHard
                ? $buildQualityMinutes
                : null;

            return IntensityPrescriptionResolver::resolve(
                $row['session_type'],
                $row['phase'],
                $inputs->raceDistanceM,
                $inputs->raceGoalTimeSec,
                $inputs->paces,
                $recent['verdict'] ?? null,
                $recent['hard_minutes'] ?? null,
                $hardMinutesAvailable,
                $work,
                $carried,
                $row['phase'] === PlanPhase::Taper && $family === 'goal_pace' ? $peakGoalPaceMinutes : null,
            );
        };

        $twoRunWeek = $inputs->runsPerWeek() === 2;
        $prescriptions = [];
        foreach ($rows as $date => $row) {
            $prescriptions[$date] = $resolve($date);
            if ($twoRunWeek) {
                $prescription = $prescriptions[$date];
                $prescriptions[$date] = $row['session_type'] === SessionType::Tempo
                    ? new IntensityPrescription(min(10, $prescription->hardMinutes), $prescription->paceBand, $prescription->paceSecPerKm, PrescriptionReason::TwoRunWeek, $prescription->raceContext)
                    : new IntensityPrescription(0, null, null, null);
            }
            if ($inputs->recovery instanceof PostRaceRecovery && $inputs->recovery->excludesQualityOn($date) && ! $prescriptions[$date]->isEasy()) {
                $prescriptions[$date] = new IntensityPrescription(0, null, null, PrescriptionReason::RaceRecovery, $prescriptions[$date]->raceContext);
            }
        }

        $trialDate = null;
        if ($trial instanceof TimeTrial && (! $unknownDemandingMinutes || $trial->aimTimeSec === null)) {
            $trialDate = self::firstQualityDate($rows, $prescriptions);
            if ($trialDate === null && $inputs->qualityDeltaFor($weekStart) >= 0) {
                $trialDate = self::firstEasyDate($rows, $workloadSessions + $priorRows, $inputs->fixedSessions + $priorRows, $inputs->recovery)
                    ?? self::longRunDate($rows, $inputs->recovery);
            }
        }
        if ($trial instanceof TimeTrial && $trialDate !== null) {
            $replaced = $rows[$trialDate]['session_type'];
            if ($rows[$trialDate]['session_type'] === SessionType::Easy || $rows[$trialDate]['session_type'] === SessionType::Long) {
                $rows[$trialDate]['session_type'] = $trial->sessionType();
            }
            $prescriptions[$trialDate] = $trial->prescription($replaced);
        }

        $sized = static fn (array $prescriptions): array => self::plannedKmByDate($rows, $multiplier, $inputs, $prescriptions);
        $fits = static function (string $date, IntensityPrescription $candidate, float $km) use ($rows, $inputs): bool {
            $row = $rows[$date];

            return $km >= SegmentGenerator::sessionKm($row['session_type'], $row['phase'], $candidate, $inputs->easyFloorKm)
                && array_any(
                    SegmentGenerator::forPrescription($row['session_type'], $row['phase'], $km, $inputs->paces, $candidate),
                    static fn (SessionSegment $segment): bool => in_array($segment->key, [SegmentKey::Main, SegmentKey::Interval], true) && $segment->paceLabel !== PaceBand::Easy,
                );
        };
        foreach ($rows as $date => $row) {
            if ($date === $trialDate || ! in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true)) {
                continue;
            }
            $full = $prescriptions[$date];
            $candidate = $full;
            while (! $candidate->isEasy() && ! $fits($date, $candidate, $sized([$date => $candidate])[$date])) {
                $candidate = $resolve($date, $candidate->hardMinutes - 1);
            }
            if ($candidate !== $full) {
                $prescriptions[$date] = $candidate->isEasy()
                    ? new IntensityPrescription(0, null, null, PrescriptionReason::DayTooShort, $candidate->raceContext)
                    : new IntensityPrescription($candidate->hardMinutes, $candidate->paceBand, $candidate->paceSecPerKm, PrescriptionReason::DayDistance, $candidate->raceContext);
            }
        }

        // Without VDOT there is no trustworthy time denominator. Keep the
        // phase/day caps, but do not invent a weekly percentage ceiling.
        $untrimmed = $prescriptions;
        $broughtBack = isset($rows[(string) $inputs->budgetOverrideDate]) ? [(string) $inputs->budgetOverrideDate => true] : [];
        $hardCeiling = $unknownDemandingMinutes ? 0 : $this->hardCeiling($rows, $sized($prescriptions), $prescriptions, $inputs, $weekStart, $workloadSessions);
        while ($hardCeiling !== null && self::hardMinutesOf(array_diff_key($prescriptions, $broughtBack)) > $hardCeiling) {
            $adjustable = array_diff_key($prescriptions, [(string) $trialDate => true], $broughtBack);
            $hardMinutes = array_map(static fn (IntensityPrescription $p): int => $p->hardMinutes, $adjustable);
            $largestHardMinutes = $hardMinutes === [] ? 0 : max($hardMinutes);
            $date = array_find_key($adjustable, static fn (IntensityPrescription $candidate): bool => $candidate->hardMinutes === $largestHardMinutes);
            if ($date === null) {
                break;
            }
            $current = $prescriptions[$date];
            $over = self::hardMinutesOf(array_diff_key($prescriptions, $broughtBack)) - $hardCeiling;
            $prescriptions[$date] = $resolve($date, max(0, $current->hardMinutes - $over));
            if ($prescriptions[$date]->hardMinutes === $current->hardMinutes) {
                break;
            }
            if ($prescriptions[$date]->isEasy()) {
                $prescriptions[$date] = new IntensityPrescription(0, null, null, PrescriptionReason::BudgetSpent, $prescriptions[$date]->raceContext);
            }

            $hardCeiling = $unknownDemandingMinutes ? 0 : $this->hardCeiling($rows, $sized($prescriptions), $prescriptions, $inputs, $weekStart, $workloadSessions);
        }
        $kmByDate = $sized($prescriptions);
        $budgets = [];
        $budget = $unknownDemandingMinutes ? null : $this->hardBudget($rows, $kmByDate, $prescriptions, $inputs, $weekStart, $workloadSessions);
        if ($budget !== null && $hardCeiling !== null) {
            foreach ($prescriptions as $date => $prescription) {
                if ($prescription->hardMinutes < $untrimmed[$date]->hardMinutes) {
                    $budgets[$date] = self::budgetNote($budget, $hardCeiling - self::hardMinutesOf(array_diff_key($prescriptions, $broughtBack)) + $prescription->hardMinutes, $untrimmed[$date]->hardMinutes);
                }
            }
        }

        $fullRows = [];
        $untrimmedKmByDate = $sized($untrimmed);
        foreach ($rows as $date => &$row) {
            $prescription = $prescriptions[$date];
            if (isset($budgets[$date])) {
                $full = $untrimmed[$date];
                $fullRows[$date] = [...$row, ...($fits($date, $full, $untrimmedKmByDate[$date]) ? $full : new IntensityPrescription(0, null, null, null))->toArray()];
            }
            if ($row['session_type'] === SessionType::Long && ! $prescription->isEasy() && ! $fits($date, $prescription, $kmByDate[$date])) {
                $prescription = new IntensityPrescription(0, null, null, PrescriptionReason::DayTooShort, $prescription->raceContext);
            }
            if ($prescription->isEasy() && $row['session_type']->isQuality() && $unknownDemandingMinutes) {
                $prescription = new IntensityPrescription(0, null, null, PrescriptionReason::UnmeasuredHardRun, $prescription->raceContext);
            }
            if ($prescription->isEasy() && in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true)) {
                $row['session_type'] = SessionType::Easy;
            }
            if (in_array($date, [$goalPaceDate, $trialDate], true) && ! $prescription->isEasy()) {
                unset($row['fall_off_tilt']);
            }
            $row = [...$row, ...$prescription->toArray(), 'prescription_budget' => $prescription === $prescriptions[$date] ? $budgets[$date] ?? null : null];
        }
        unset($row);

        $longDate = array_find_key($rows, static fn (array $row): bool => $row['session_type'] === SessionType::Long && $row['prescribed_hard_minutes'] === 0);
        if ($fastFinish instanceof FastFinishLongRun && $longDate !== null && ! $unknownDemandingMinutes && ! $twoRunWeek
            && $kmByDate[$longDate] <= $longestKm
            && (!$inputs->recovery instanceof PostRaceRecovery || ! $inputs->recovery->excludesQualityOn($longDate))) {
            $withFinish = $rows;
            $withFinish[$longDate] = [...$rows[$longDate], ...$fastFinish->prescription($kmByDate[$longDate])->toArray()];
            $asPrescriptions = array_map(self::prescriptionOfRow(...), $withFinish);
            $ceiling = $this->hardCeiling($withFinish, $kmByDate, $asPrescriptions, $inputs, $weekStart, $workloadSessions);
            $booked = array_sum(array_column(array_diff_key($withFinish, $broughtBack), 'prescribed_hard_minutes'));
            if ($ceiling === null || $booked <= $ceiling || isset($broughtBack[$longDate])) {
                $rows = $withFinish;
            } else {
                $finishMinutes = $withFinish[$longDate]['prescribed_hard_minutes'];
                $finishBudget = $this->hardBudget($withFinish, $kmByDate, $asPrescriptions, $inputs, $weekStart, $workloadSessions);
                $fullRows[$longDate] = $withFinish[$longDate];
                $rows[$longDate]['prescription_reason'] = PrescriptionReason::NoFastFinishBudget;
                $rows[$longDate]['prescription_budget'] = $finishBudget === null ? null : self::budgetNote($finishBudget, $ceiling - $booked + $finishMinutes, $finishMinutes);
            }
        }

        $weekBudget = $this->hardBudget($rows, $kmByDate, array_map(self::prescriptionOfRow(...), $rows), $inputs, $weekStart, $workloadSessions);
        $weekCap = $weekBudget === null ? null : (int) floor($weekBudget['cap']);
        $rows = array_map(static fn (array $row): array => [...$row, 'week_hard_cap_minutes' => $weekCap], $rows);

        $fixed = $workloadSessions + $priorRows;
        $hardDayOverride = isset($rows[(string) $inputs->hardDayOverrideDate]) ? $inputs->hardDayOverrideDate : null;
        $capped = self::capQualityAroundWeeklyHardDays($rows, $fixed, $weekStart, $hardDayOverride);
        foreach ($fullRows as $date => $full) {
            if (($capped[$date]['prescription_budget'] ?? null) === null) {
                continue;
            }
            $broughtBackWeek = self::capQualityAroundWeeklyHardDays([...$rows, $date => [...$rows[$date], ...$full]], $fixed, $weekStart, $hardDayOverride);
            if ($broughtBackWeek[$date]['prescribed_hard_minutes'] === 0 || self::displacesAnother($broughtBackWeek, $capped, $date)) {
                $capped[$date]['prescription_budget'] = null;
            }
        }

        foreach ($capped as $date => &$row) {
            $row['hard_day_restorable'] = false;
            if ($hardDayOverride !== null || $row['prescription_reason']?->isHardDayCount() !== true) {
                continue;
            }
            $broughtBackWeek = self::capQualityAroundWeeklyHardDays($rows, $fixed, $weekStart, $date);
            $row['hard_day_restorable'] = $broughtBackWeek[$date]['prescribed_hard_minutes'] === $rows[$date]['prescribed_hard_minutes']
                && ! self::displacesAnother($broughtBackWeek, $capped, $date);
        }
        unset($row);

        return $capped;
    }

    /**
     * @param  array<string, array{prescribed_hard_minutes: int, ...}>  $broughtBackWeek
     * @param  array<string, array{prescribed_hard_minutes: int, ...}>  $week
     */
    private static function displacesAnother(array $broughtBackWeek, array $week, string $date): bool
    {
        return array_any($week, static fn (array $row, string $other): bool => $other !== $date
            && $broughtBackWeek[$other]['prescribed_hard_minutes'] !== $row['prescribed_hard_minutes']);
    }

    /** @param array{prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...} $row */
    private static function prescriptionOfRow(array $row): IntensityPrescription
    {
        return new IntensityPrescription($row['prescribed_hard_minutes'], $row['prescribed_pace_band'], $row['prescribed_pace_sec_per_km'], $row['prescription_reason'], $row['prescription_race_context']);
    }

    /** @param array<string, IntensityPrescription> $prescriptions */
    private static function hardMinutesOf(array $prescriptions): int
    {
        return array_sum(array_map(static fn (IntensityPrescription $p): int => $p->hardMinutes, $prescriptions));
    }

    /**
     * @param  array{cap: float, spent: float}  $budget
     * @return array{cap_minutes: int, left_minutes: int, needed_minutes: int}
     */
    private static function budgetNote(array $budget, int $leftMinutes, int $neededMinutes): array
    {
        return ['cap_minutes' => (int) floor($budget['cap']), 'left_minutes' => max(0, $leftMinutes), 'needed_minutes' => $neededMinutes];
    }

    /**
     * The week's first Tempo or Interval that is still prescribed as quality.
     *
     * @param  array<string, array{session_type: SessionType, ...}>  $rows
     * @param  array<string, IntensityPrescription>  $prescriptions
     */
    private static function firstQualityDate(array $rows, array $prescriptions): ?string
    {
        $dates = array_keys($rows);
        sort($dates);

        return array_find($dates, static fn (string $date): bool => in_array($rows[$date]['session_type'], [SessionType::Tempo, SessionType::Interval], true)
            && ! $prescriptions[$date]->isEasy());
    }

    /**
     * The week's long run, when a race recovery leaves it open to hard work.
     *
     * @param  array<string, array{session_type: SessionType, ...}>  $rows
     */
    private static function longRunDate(array $rows, ?PostRaceRecovery $recovery): ?string
    {
        return array_find(array_keys($rows), static fn (string $date): bool => $rows[$date]['session_type'] === SessionType::Long
            && (! $recovery instanceof PostRaceRecovery || ! $recovery->excludesQualityOn($date)));
    }

    /**
     * The week's first Easy run a race recovery leaves open to hard work, at
     * least two days from every long run, next week's included, and hard day.
     *
     * @param  array<string, array{session_type: SessionType, ...}>  $rows
     * @param  array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, demanding?: bool, ...}>  $workload
     * @param  array<string, array{session_type: SessionType, ...}>  $planned
     */
    private static function firstEasyDate(array $rows, array $workload, array $planned, ?PostRaceRecovery $recovery): ?string
    {
        $longOrRace = array_keys(array_filter($rows + $planned, static fn (array $row): bool => in_array($row['session_type'], [SessionType::Long, SessionType::Race], true)));
        $anchors = [
            ...$longOrRace,
            ...array_map(static fn (string $date): string => Carbon::parse($date)->addWeek()->toDateString(), $longOrRace),
            ...array_keys(array_filter($workload, static fn (array $session): bool => $session['session_type'] === SessionType::Long || self::isHardDay($session))),
        ];
        $dates = array_keys($rows);
        sort($dates);

        return array_find($dates, static fn (string $date): bool => $rows[$date]['session_type'] === SessionType::Easy
            && (! $recovery instanceof PostRaceRecovery || ! $recovery->excludesQualityOn($date))
            && ! array_any($anchors, static fn (string $anchor): bool => self::daysApart($date, $anchor) < 2));
    }

    /**
     * @param array<string, array{phase: PlanPhase, session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}> $rows
     * @param array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, duration_minutes?: float, demanding?: bool, ...}> $fixedSessions
     * @return array<string, array{phase: PlanPhase, session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}>
     */
    private static function capQualityAroundWeeklyHardDays(array $rows, array $fixedSessions, Carbon $weekStart, ?string $countExempt = null): array
    {
        $weekStartDate = $weekStart->toDateString();
        $weekEndDate = $weekStart->copy()->addDays(6)->toDateString();
        $fixedHardOffsets = [];
        $longOffsets = [];
        foreach ($fixedSessions as $date => $session) {
            if (self::isHardDay($session)) {
                if ($date >= $weekStartDate && $date <= $weekEndDate) {
                    $fixedHardOffsets[] = $date;
                }
            }
            if (self::isHardDay($session) || $session['session_type'] === SessionType::Long) {
                $longOffsets[] = $date;
            }
        }

        foreach ($rows as $date => $row) {
            if ($row['session_type'] === SessionType::Race) {
                $fixedHardOffsets[] = $date;
            }
            if ($row['session_type'] === SessionType::Long) {
                $longOffsets[] = $date;
            }
        }

        $countedHardDays = count(array_diff($fixedHardOffsets, [(string) $countExempt]));
        $generatedHardLongDates = array_keys(array_filter($rows, static fn (array $row): bool =>
            $row['session_type'] === SessionType::Long
            && $row['prescribed_pace_band'] === PaceBand::Marathon
            && $row['prescribed_hard_minutes'] > 0));
        foreach ($generatedHardLongDates as $date) {
            $tooCloseToHardDay = array_any($longOffsets, static fn (string $other): bool => $other !== $date && self::daysApart($date, $other) < 2);
            if (($countedHardDays >= 2 && $date !== $countExempt) || $tooCloseToHardDay) {
                $rows[$date] = [
                    ...$rows[$date],
                    'prescribed_hard_minutes' => 0,
                    'prescribed_pace_band' => null,
                    'prescribed_pace_sec_per_km' => null,
                    'prescription_reason' => $tooCloseToHardDay ? PrescriptionReason::HardDaySpacing : PrescriptionReason::HardDaysFull,
                    'prescription_race_context' => null,
                    'prescription_budget' => null,
                ];
                $generatedHardLongDates = array_values(array_diff($generatedHardLongDates, [$date]));
            }
        }

        $qualityDates = array_keys(array_filter($rows, static fn (array $row): bool =>
            in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true) && $row['prescribed_hard_minutes'] > 0));

        $protectedOffsets = array_values(array_unique([...$fixedHardOffsets, ...$longOffsets]));
        $recoveryByDate = [];
        foreach ($qualityDates as $date) {
            $recoveryByDate[$date] = $protectedOffsets === []
                ? PHP_INT_MAX
                : min(array_map(static fn (string $protected): int => self::daysApart($date, $protected), $protectedOffsets));
        }
        $isTrial = static fn (string $date): bool => TimeTrial::isTrial($rows[$date]['prescription_race_context']);
        usort($qualityDates, static fn (string $left, string $right): int =>
            ($isTrial($right) <=> $isTrial($left)) ?: ($recoveryByDate[$right] <=> $recoveryByDate[$left]) ?: strcmp($right, $left));
        if (in_array($countExempt, $qualityDates, true)) {
            $qualityDates = [...array_diff($qualityDates, [$countExempt]), $countExempt];
        }

        $qualityLimit = max(0, 2 - $countedHardDays - count(array_diff($generatedHardLongDates, [$countExempt])));
        $keptHardOffsets = [];
        $keptQualityCount = 0;
        foreach ($qualityDates as $date) {
            $tooCloseToHardDay = array_any(
                [...$protectedOffsets, ...$keptHardOffsets],
                static fn (string $hardDate): bool => self::daysApart($date, $hardDate) < 2,
            );
            if (($date === $countExempt || $keptQualityCount < $qualityLimit) && ! $tooCloseToHardDay) {
                $keptQualityCount += $date === $countExempt ? 0 : 1;
                $keptHardOffsets[] = $date;

                continue;
            }

            $rows[$date] = [
                ...$rows[$date],
                'session_type' => SessionType::Easy,
                'prescribed_hard_minutes' => 0,
                'prescribed_pace_band' => null,
                'prescribed_pace_sec_per_km' => null,
                'prescription_reason' => $tooCloseToHardDay ? PrescriptionReason::HardDaySpacing : PrescriptionReason::HardDaysFull,
                'prescription_race_context' => null,
                'prescription_budget' => null,
            ];
        }

        $hardDates = [...$fixedHardOffsets, ...$generatedHardLongDates, ...$keptHardOffsets];
        foreach ($rows as $date => $row) {
            if ($row['session_type'] !== SessionType::Long || $row['prescribed_hard_minutes'] === 0 || ! FastFinishLongRun::isFastFinish($row['prescription_race_context'])) {
                continue;
            }
            $tooCloseToHardDay = array_any($hardDates, static fn (string $hardDate): bool => self::daysApart($date, $hardDate) < 2);
            if (($date === $countExempt || count(array_diff($hardDates, [$countExempt])) < 2) && ! $tooCloseToHardDay) {
                $hardDates[] = $date;

                continue;
            }

            $rows[$date] = [
                ...$row,
                'prescribed_hard_minutes' => 0,
                'prescribed_pace_band' => null,
                'prescribed_pace_sec_per_km' => null,
                'prescription_reason' => $tooCloseToHardDay ? PrescriptionReason::NoFastFinishSpacing : PrescriptionReason::NoFastFinishHardDays,
                'prescription_race_context' => null,
            ];
        }

        return $rows;
    }

    private static function daysApart(string $date, string $other): int
    {
        $utc = new DateTimeZone('UTC');

        return intdiv(abs(new DateTimeImmutable($date, $utc)->getTimestamp() - new DateTimeImmutable($other, $utc)->getTimestamp()), 86_400);
    }

    /**
     * @param array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, demanding?: bool, ...} $row
     */
    private static function isHardDay(array $row): bool
    {
        return ($row['demanding'] ?? false)
            || $row['session_type'] === SessionType::Race
            || (in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true)
                && ($row['prescribed_hard_minutes'] > 0 || (array_key_exists('hard_minutes', $row) && $row['hard_minutes'] === null)))
            || ($row['session_type'] === SessionType::Long
                && $row['prescribed_pace_band'] !== null
                && $row['prescribed_hard_minutes'] > 0);
    }

    /** @param array<string, array{session_type: SessionType, phase: PlanPhase, ...}> $rows
     *  @param array<string, float> $kmByDate
     *  @param array<string, IntensityPrescription> $prescriptions
     *  @param array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, duration_minutes?: float, demanding?: bool}> $workloadSessions
     */
    private function hardCeiling(array $rows, array $kmByDate, array $prescriptions, PlanInputs $inputs, Carbon $weekStart, array $workloadSessions): ?int
    {
        $budget = $this->hardBudget($rows, $kmByDate, $prescriptions, $inputs, $weekStart, $workloadSessions);

        return $budget === null ? null : max(0, (int) floor($budget['cap'] - $budget['spent']));
    }

    /** @param array<string, array{session_type: SessionType, phase: PlanPhase, ...}> $rows
     *  @param array<string, float> $kmByDate
     *  @param array<string, IntensityPrescription> $prescriptions
     *  @param array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, duration_minutes?: float, demanding?: bool}> $workloadSessions
     *  @return array{cap: float, spent: float}|null
     */
    private function hardBudget(array $rows, array $kmByDate, array $prescriptions, PlanInputs $inputs, Carbon $weekStart, array $workloadSessions): ?array
    {
        if ($inputs->paces === null) {
            return null;
        }

        $totalMinutes = 0.0;
        $spentHardMinutes = 0.0;
        foreach ($rows as $date => $row) {
            $segments = $row['session_type']->isQuality()
                ? SegmentGenerator::forPrescription($row['session_type'], $row['phase'], $kmByDate[$date], $inputs->paces, $prescriptions[$date])
                : SegmentGenerator::forCoreKm($row['session_type'], $row['phase'], $inputs->raceDistanceM, $kmByDate[$date], $inputs->paces, $inputs->raceGoalTimeSec);

            foreach ($segments as $segment) {
                if ($segment->minutes !== null) {
                    $totalMinutes += $segment->minutes;
                    if ($row['session_type'] === SessionType::Race) {
                        $spentHardMinutes += $segment->minutes;
                    }
                }
            }
        }

        $end = $weekStart->copy()->addDays(6)->toDateString();
        foreach ($workloadSessions as $date => $session) {
            if ($date < $weekStart->toDateString() || $date > $end || isset($rows[$date])) {
                continue;
            }
            $hard = array_key_exists('hard_minutes', $session) ? $session['hard_minutes'] : $session['prescribed_hard_minutes'];
            $spentHardMinutes += $hard ?? 0;
            $totalMinutes += $session['duration_minutes'] ?? 0;
        }

        $locked = $weekStart->toDateString() === $inputs->currentWeekStart()->toDateString() ? $inputs->lockedHardCapMinutes : null;

        return ['cap' => $locked ?? $totalMinutes * 0.3, 'spent' => $spentHardMinutes];
    }

    /** @return array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, duration_minutes?: float, demanding?: bool}> */
    private static function workloadSessions(PlanInputs $inputs): array
    {
        $sessions = $inputs->fixedSessions;
        $actuals = [];
        foreach ($inputs->actualSessions as $actual) {
            $date = $actual['date'];
            $actuals[$date] ??= ['session_type' => SessionType::Easy, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'hard_minutes' => 0.0, 'duration_minutes' => 0, 'demanding' => false];
            $actuals[$date]['duration_minutes'] += $actual['duration_minutes'] ?? 0;
            $actuals[$date]['demanding'] = $actuals[$date]['demanding'] || $actual['demanding'];
            $actuals[$date]['hard_minutes'] = $actuals[$date]['hard_minutes'] === null || ($actual['hard_minutes'] === null && $actual['demanding'])
                ? null
                : $actuals[$date]['hard_minutes'] + ($actual['hard_minutes'] ?? 0);
            if ($actual['hard_minutes'] === null && isset($sessions[$date]) && self::isHardDay($sessions[$date])) {
                $actuals[$date]['session_type'] = $sessions[$date]['session_type'];
                $actuals[$date]['prescribed_hard_minutes'] = $sessions[$date]['prescribed_hard_minutes'];
                $actuals[$date]['prescribed_pace_band'] = $sessions[$date]['prescribed_pace_band'];
                $actuals[$date]['hard_minutes'] = null;
            }
        }

        return $actuals + $sessions;
    }

    /**
     * @param  array<string, array{deferred_time_trial?: array{moved_to: string|null, distance_m: int}, ...}>  $rows
     * @return array{distance_m: int, moved_to: string|null}|null
     */
    private static function deferredTimeTrial(PlanInputs $inputs, array $rows): ?array
    {
        $weekEnd = $inputs->currentWeekStart()->addDays(6)->toDateString();
        foreach ($rows as $date => $row) {
            if ($date <= $weekEnd) {
                return $row['deferred_time_trial'] ?? null;
            }
        }

        return null;
    }

    /**
     * The volume floor this week gives way to, recorded so the Plan tab can
     * say so: only when the adapter's deload actually turned the week down,
     * which a Taper week never is.
     *
     * @param  array<string, array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, ...}>  $rows
     */
    private static function overriddenFloorKm(PlanInputs $inputs, array $rows): ?float
    {
        if ($inputs->volumeFloorKm === null || ! $inputs->adaptation['deload']) {
            return null;
        }

        $weekEnd = $inputs->currentWeekStart()->addDays(6)->toDateString();
        foreach ($rows as $date => $row) {
            if ($date <= $weekEnd) {
                return $row['phase'] === PlanPhase::Deload ? $inputs->volumeFloorKm : null;
            }
        }

        return null;
    }

    /**
     * The horizon's worth of weeks starting at the current one, each carrying the multiplier its
     * position in the WHOLE arc earns (slicing happens after the multipliers are computed).
     *
     * The reactive deload lands before the multipliers, so a week the adapter turns down is not
     * counted as a Build week by the weeks after it; Taper weeks are left alone. `$flat` holds the
     * arc at 1.0 outside its dips: a self-scaled arc always, a race block while its increases are
     * held. A season whose stored window outlasts its own arc holds on its last arc week.
     *
     * @param  list<array{week_start: Carbon, phase: PlanPhase, zone: string}>  $arc
     * @return list<array{week_start: Carbon, phase: PlanPhase, zone: string, multiplier: float}>
     */
    private static function sliceFromCurrentWeek(array $arc, Carbon $arcStart, Carbon $currentWeekStart, bool $deload, bool $flat, ?PostRaceRecovery $recovery, int $taperWeeksRun, int $horizonWeeks): array
    {
        if ($arc === []) {
            return [];
        }

        $offset = min(count($arc) - 1, max(0, (int) $arcStart->diffInWeeks($currentWeekStart)));

        $phases = array_map(static fn (array $week): PlanPhase => $week['phase'], $arc);
        $weeksLeft = count($arc) - $offset;
        if ($phases[$offset] === PlanPhase::Taper && $weeksLeft > 1 && $taperWeeksRun + $weeksLeft > self::LONGEST_TAPER_WEEKS) {
            $phases[$offset] = PlanPhase::Peak;
        }
        if ($deload && $phases[$offset] !== PlanPhase::Taper) {
            $phases[$offset] = PlanPhase::Deload;
        }
        foreach ($arc as $index => $week) {
            if ($recovery instanceof PostRaceRecovery && $recovery->deloadsWeek($week['week_start']) && $phases[$index] !== PlanPhase::Taper) {
                $phases[$index] = PlanPhase::Deload;
            }
        }
        $multipliers = PhaseSchedule::volumeMultipliers($phases, $flat, array_column($arc, 'zone'));

        $weeks = [];
        foreach (array_slice($arc, $offset, $horizonWeeks, preserve_keys: true) as $index => $week) {
            $weeks[] = [
                'week_start' => $week['week_start'],
                'phase' => $phases[$index],
                'zone' => $week['zone'],
                'multiplier' => $multipliers[$index],
            ];
        }

        return $weeks;
    }
}

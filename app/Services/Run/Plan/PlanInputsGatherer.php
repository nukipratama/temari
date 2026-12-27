<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Metrics\ResolveHardEffortsAction;
use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Actions\Run\Plan\ResolveRecentLongestRunAction;
use App\Enums\IntentVerdict;
use App\Enums\PaceBand;
use App\Enums\PlanOverrideKind;
use App\Enums\PlanPhase;
use App\Enums\PlannedSessionStatus;
use App\Enums\RaceChangeKind;
use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Models\ActivityDetail;
use App\Models\PerformanceEvidence;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\RaceGoalChange;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Metrics\RecentTrainingStress;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Support\Numeric;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The database side of a regeneration: the athlete's season, active race,
 * stated preferences, behavioral baseline, the days they have fixed or
 * already run, and how long the race projects to take them. Everything
 * {@see Periodizer} reads, gathered in one place so
 * {@see Periodizer::rowsFor()} can stay pure.
 */
final readonly class PlanInputsGatherer
{
    private const int RESUME_TRAILING_WEEKS = 4;

    private const int RESUME_MIN_WEEKS = 2;

    public function __construct(
        private TrainingBaseline $baseline,
        private SeasonService $seasonService,
        private PlanAdapter $planAdapter,
        private ResolveActiveRaceAction $activeRace,
        private VdotEstimator $vdotEstimator,
        private TrainingPaceCalculator $paceCalculator,
        private RecentTrainingStress $trainingStress,
        private ResolveTrailingWeeksAction $trailingWeeks,
        private RaceAmbitionAssessor $ambition,
        private RaceOutcomeMatcher $raceOutcomes,
        private ResolveHardEffortsAction $hardEfforts,
        private ResolveRecentLongestRunAction $recentLongestRun,
        private SessionMatcher $sessionMatcher,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ?PlanProjection $projection = null,
    ) {
    }

    /** The same gathering reading a projection, for {@see self::atWeek()} alone. */
    public function reading(PlanProjection $projection): self
    {
        return clone($this, [
            'baseline' => $this->baseline->reading($projection),
            'planAdapter' => $this->planAdapter->reading($projection),
            'activeRace' => $projection->activeRace,
            'trailingWeeks' => $projection->weeks,
            'recentLongestRun' => $projection->longestRun,
            'plannedSessions' => $projection->sessions,
            'projection' => $projection,
        ]);
    }

    public function forUser(User $user, Carbon $today, bool $growAnchor = false): PlanInputs
    {
        $this->plannedSessions->forget($user->id);

        // Keeps the season in lockstep with the plan's own mode: a race
        // set/cleared since the last call, or a self-scaled season's 12-week
        // expiry, both take effect here — see SeasonService's own docblock.
        $season = $this->seasonService->ensureCurrent($user, $today);
        $this->seasonService->releaseHeldIncreases($season, $user, $today);
        if ($growAnchor) {
            $this->seasonService->growAnchor($season, $user, $today);
        }

        return $this->forSeason($user, $today, $season);
    }

    /** The inputs under a season that already stands, writing nothing. */
    public function forSeason(User $user, Carbon $today, Season $season): PlanInputs
    {
        $today = $today->copy()->startOfDay();
        $currentWeekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        // One read wide enough to serve every rule below from memory.
        $this->seasonRows($user, $today, $season);

        $race = ($this->activeRace)($user->id);
        $estimate = $this->vdotEstimator->estimate($user, $today);
        $ambition = $race instanceof RaceGoal ? $this->ambition->assess($user, $race, $today) : null;
        $layout = $this->baseline->weekLayout($user, $today);
        $baseline = $this->baseline->forSeason($user, $today, $season);
        $qualitySlot = PlanInputs::holdsQualitySlot($layout['run_days'] === null ? $baseline['sessions_per_week'] : count($layout['run_days']), $layout['two_run_quality_eligible']);
        $trialDistanceM = TimeTrial::distanceFor($race instanceof RaceGoal && $estimate !== null && $qualitySlot ? (float) $race->distance_m : null, $baseline['long_run_progression_cap_km']);
        $trialReadings = $this->timeTrialReadings($user, $estimate, $currentWeekStart);
        $paces = $this->paceCalculator->fromVdotResult($estimate);
        $raceRevisedAt = $race instanceof RaceGoal ? $this->raceRevisedAt($race) : null;
        $actualSessions = self::budgetActuals($this->trainingStress->forUser($user, $today, 14)['sessions']);
        $currentWeekAdaptation = PlanAdaptation::query()
            ->where('user_id', $user->id)
            ->where('week_start', $currentWeekStart->toDateString())
            ->first(['override_kind', 'override_date', 'hard_cap_minutes', 'dropped_quality']);
        $restoredDay = $currentWeekAdaptation?->override_kind === PlanOverrideKind::WeeklyDrop ? $currentWeekAdaptation->override_date : null;
        $refundableDay = in_array($currentWeekAdaptation?->override_kind, [PlanOverrideKind::WeeklyDrop, PlanOverrideKind::BudgetDrop, PlanOverrideKind::HardDayDrop], true) ? $currentWeekAdaptation->override_date : null;

        return new PlanInputs(
            ...$this->fromHistory($user, $today, $season, $baseline, $layout, $race, $paces, $raceRevisedAt),
            userId: $user->id,
            today: $today,
            seasonStart: $season->starts_at,
            seasonEnd: $season->ends_at,
            recovery: $this->postRaceRecovery($user, $today),
            raceDate: $race?->race_date,
            raceDistanceM: $race instanceof RaceGoal ? (float) $race->distance_m : null,
            runDays: $layout['run_days'],
            longRunDay: $layout['long_run_day'],
            adaptation: $this->planAdapter->forWeek($user, $currentWeekStart, $today, $race, $ambition),
            // How long the race will take this athlete, not how far it is: the
            // same 10K is a VO2max event for one runner and a threshold event
            // for another, and only the time the plan trains for can tell them apart.
            projectedRaceSeconds: $layout['projected_race_seconds'],
            raceGoalTimeSec: $ambition?->prescribedTimeSec(),
            paces: $paces,
            actualSessions: $actualSessions,
            fallOffTilt: $layout['fall_off_tilt'],
            raceAmbitionState: $ambition?->state,
            raceAmbitionGapPct: $ambition?->gapPct,
            raceSteppingStonePaceSecPerKm: $ambition?->steppingStonePaceSecPerKm,
            timeTrialAimSec: $trialReadings[$trialDistanceM]['aim_sec'],
            timeTrials: $this->timeTrials($user, $season->starts_at->copy()->startOfWeek(Carbon::MONDAY), $today),
            timeTrialEvidenceDates: $trialReadings[$trialDistanceM]['evidence_dates'],
            timeTrialReadings: $trialReadings,
            raceSupportedTimeSec: $ambition?->supportedTimeSec,
            supportedTenKTimeSec: $this->supportedTimeSec($estimate, 10_000),
            qualityRestored: $restoredDay instanceof Carbon,
            restoredDayOpen: $refundableDay instanceof Carbon && ! $refundableDay->lt($today) && $this->sessionMatcher->activityByDate($user, $refundableDay, $refundableDay) === [],
            lockedHardCapMinutes: $currentWeekAdaptation?->hard_cap_minutes,
            budgetOverrideDate: $currentWeekAdaptation?->override_kind === PlanOverrideKind::BudgetDrop ? $currentWeekAdaptation->override_date?->toDateString() : null,
            hardDayOverrideDate: $currentWeekAdaptation?->override_kind === PlanOverrideKind::HardDayDrop ? $currentWeekAdaptation->override_date?->toDateString() : null,
            droppedQuality: $currentWeekAdaptation?->dropped_quality,
            raceRevisedAt: $raceRevisedAt,
        );
    }

    /** `$known` for the same day as if its race had just moved, under the season's level for that race. */
    public function withMovedRace(User $user, Season $season, PlanInputs $known, RaceGoal $race): PlanInputs
    {
        $activeRace = new ResolveActiveRaceAction();
        $activeRace->remember($user->id, $race);
        $baseline = $this->baseline->withRace($activeRace);
        $revisedAt = $this->raceRevisedAt($race);

        return $known->withMovedRace([
            ...$this->fromHistory($user, $known->today, $season, $baseline->forSeason($user, $known->today, $season), $baseline->weekLayout($user, $known->today), $race, $known->paces, $revisedAt),
            'seasonEnd' => $season->ends_at,
            'raceDate' => $race->race_date,
            'raceRevisedAt' => $revisedAt,
        ]);
    }

    /** @return Collection<int, PlannedSession> every row the rules read: from the season's start, or six weeks back, to the horizon's end */
    public function seasonRows(User $user, Carbon $today, Season $season): Collection
    {
        return ($this->plannedSessions)($user->id, $season->starts_at->min($today->copy()->subDays(42))->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), self::horizonEnd($today)->toDateString());
    }

    /**
     * The inputs a later Monday's regeneration would gather from the projection this reads, carrying
     * over what a projection cannot know: fitness, race results and the runs already behind today.
     */
    public function atWeek(User $user, Carbon $monday, Season $season, PlanInputs $known): PlanInputs
    {
        $race = ($this->activeRace)($user->id);
        $layout = $this->baseline->weekLayout($user, $monday);
        $trials = [
            ...array_values(array_filter($known->timeTrials, static fn (array $trial): bool => $trial['date'] < $known->today->toDateString())),
            ...$this->timeTrials($user, $known->today, $monday),
        ];

        $week = $known->at([
            'today' => $monday->copy(),
            'adaptation' => $this->planAdapter->forWeek($user, $monday, $monday, null),
            'timeTrials' => $trials,
            ...$this->fromHistory($user, $monday, $season, $this->baseline->forSeason($user, $monday, $season), $layout, $race, $known->paces, $known->raceRevisedAt),
        ]);
        $distanceM = $week->timeTrialDistanceM();
        $reading = $known->timeTrialReadings[$distanceM];
        $trialsRun = array_filter($trials, static fn (array $trial): bool => ! $trial['skipped'] && ($trial['distance_m'] ?? $distanceM) === $distanceM);

        return $week->at([
            'timeTrialAimSec' => $reading['aim_sec'],
            'timeTrialEvidenceDates' => array_values(array_unique([...$reading['evidence_dates'], ...array_column($trialsRun, 'date')])),
        ]);
    }

    /**
     * Every input read from the plan's own rows, the weeks run and the season's level.
     *
     * @param  array{sessions_per_week: int, long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, easy_floor_km: float|null, ...}  $baseline
     * @param  array{two_run_quality_eligible: bool, ...}  $layout
     * @param  array{easy: int, marathon: int, threshold: int, interval: int}|null  $paces
     * @return array{sessionsPerWeek: int, pinnedDates: array<string, true>, settledDates: array<string, true>, volumeFloorKm: float|null, increasesHeld: bool, longRunBaselineKm: float, longRunCapKm: LongRunCap, longRunProgressionCapKm: float, easyFloorKm: float|null, recentPrescriptions: array<string, array{verdict: IntentVerdict, hard_minutes: int}>, fixedSessions: array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, duration_minutes?: float, demanding?: bool}>, twoRunQualityEligible: bool, resumeTrailingMeanKm: float|null, lastBuildQualityHardMinutes: int|null, lastPeakGoalPaceHardMinutes: int|null, longestRunSoFarKm: float, lastFastFinishDate: string|null, taperWeeksRun: int}
     */
    private function fromHistory(User $user, Carbon $today, Season $season, array $baseline, array $layout, ?RaceGoal $race, ?array $paces, ?Carbon $raceRevisedAt): array
    {
        $currentWeekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        // A day that already carries a verdict is the record of what was run, not a slot left to plan.
        ['pinned' => $pinnedDates, 'settled' => $settledDates, 'fixed' => $fixedSessions] = $this->fixedPlanDaysIn($user, $currentWeekStart->copy()->subWeek(), $today, self::horizonEnd($today), $baseline, $paces);
        $sixWeeksBack = $currentWeekStart->copy()->subWeeks(6)->toDateString();
        $weeks = ($this->trailingWeeks)($user->id, $currentWeekStart->copy()->subDay()->toDateString(), 6)
            ->filter(static fn (WeeklySnapshot $week): bool => $week->weekEndingDay() >= $sixWeeksBack);
        $taperWeeksRun = $race instanceof RaceGoal ? $this->taperWeeksRun($user, $currentWeekStart) : 0;
        $taperStart = $currentWeekStart->copy()->subWeeks($taperWeeksRun)->toDateString();

        return [
            'sessionsPerWeek' => $baseline['sessions_per_week'],
            'pinnedDates' => $pinnedDates,
            'settledDates' => $settledDates,
            'volumeFloorKm' => $season->volume_floor_km,
            'increasesHeld' => $season->increases_held,
            'longRunBaselineKm' => $baseline['long_run_km'],
            'longRunCapKm' => $baseline['long_run_cap_km'],
            'longRunProgressionCapKm' => $baseline['long_run_progression_cap_km'],
            'easyFloorKm' => $baseline['easy_floor_km'],
            'recentPrescriptions' => $this->recentPrescriptions($user, $today),
            'fixedSessions' => $fixedSessions,
            'twoRunQualityEligible' => $layout['two_run_quality_eligible'],
            'resumeTrailingMeanKm' => self::resumeTrailingMeanKm($raceRevisedAt, $weeks->filter(static fn (WeeklySnapshot $week): bool => $week->weekEndingDay() < $taperStart), $currentWeekStart),
            'lastBuildQualityHardMinutes' => $this->lastBuildQualityHardMinutes($user, $today),
            'lastPeakGoalPaceHardMinutes' => $race instanceof RaceGoal ? $this->lastPeakGoalPaceHardMinutes($user, $today, GoalPaceWork::kindFor((float) $race->distance_m)) : null,
            'longestRunSoFarKm' => $this->longestRunSoFarKm($user, $today, $season->starts_at, $baseline),
            'lastFastFinishDate' => $this->lastFastFinishDate($user, $today),
            'taperWeeksRun' => $taperWeeksRun,
        ];
    }

    private function taperWeeksRun(User $user, Carbon $currentWeekStart): int
    {
        $phaseByWeek = ($this->plannedSessions)($user->id, $currentWeekStart->copy()->subWeeks(self::RESUME_TRAILING_WEEKS)->toDateString(), $currentWeekStart->copy()->subDay()->toDateString())
            ->sortByDesc(static fn (PlannedSession $session): string => $session->day())
            ->mapWithKeys(static fn (PlannedSession $session): array => [$session->weekStartDay() => $session->phase]);

        $run = 0;
        while (($phaseByWeek[$currentWeekStart->copy()->subWeeks($run + 1)->toDateString()] ?? null) === PlanPhase::Taper) {
            $run++;
        }

        return $run;
    }

    /**
     * The runs the weekly hard-minute budget has spent, read the way the periodizer reads them.
     *
     * @param  list<array{date: string, duration_minutes: int|null, non_easy_minutes: float|null, lap_threshold_minutes: float|null, gap_threshold_minutes: float|null, demanding: bool, ...}>  $sessions
     * @return list<array{date: string, duration_minutes: int|null, hard_minutes: float|null, demanding: bool}>
     */
    public static function budgetActuals(array $sessions): array
    {
        return array_map(static fn (array $session): array => [
            'date' => $session['date'],
            'duration_minutes' => $session['duration_minutes'],
            'hard_minutes' => $session['non_easy_minutes'] ?? $session['lap_threshold_minutes'] ?? $session['gap_threshold_minutes'],
            'demanding' => $session['demanding'] || ($session['non_easy_minutes'] ?? 0) >= 10,
        ], $sessions);
    }

    private function postRaceRecovery(User $user, Carbon $today): ?PostRaceRecovery
    {
        $races = RaceGoal::query()
            ->where('user_id', $user->id)
            ->whereBetween('race_date', [$today->copy()->subDays(14)->toDateString(), $today->toDateString()])
            ->where(static fn (Builder $query): Builder => $query->whereNull('outcome')->orWhereNotIn('outcome', [RaceOutcome::DidNotRun->value, RaceOutcome::Cancelled->value]))
            ->orderByDesc('race_date')
            ->get();

        foreach ($races as $race) {
            $distanceRunM = $race->outcome === RaceOutcome::Confirmed
                ? Numeric::float(ActivityDetail::query()->where('activity_id', $race->outcome_activity_id)->value('distance') ?? $race->distance_m)
                : $this->raceOutcomes->candidates($race)->first()['distance_m'] ?? null;
            if ($distanceRunM !== null) {
                return PostRaceRecovery::after($race->race_date, $distanceRunM);
            }
        }

        return null;
    }

    /** @param  array{vdot: float, ...}|null  $estimate */
    private function supportedTimeSec(?array $estimate, int $distanceM): ?int
    {
        $seconds = $estimate === null ? null : $this->vdotEstimator->raceTimeForVdot($estimate['vdot'], $distanceM);

        return $seconds === null ? null : (int) round($seconds);
    }

    /** @return list<array{date: string, retry: bool, baseline: bool, skipped: bool, distance_m: int}> */
    private function timeTrials(User $user, Carbon $from, Carbon $today): array
    {
        $trials = ($this->plannedSessions)($user->id, $from->toDateString(), self::horizonEnd($today)->toDateString())
            ->filter(static fn (PlannedSession $session): bool => TimeTrial::isTrial($session->prescription_race_context)
                && ($session->date->lt($today) || $session->pinned || $session->skipped || $session->status !== PlannedSessionStatus::Planned));
        $first = $trials->first();
        if ($first === null) {
            return [];
        }

        $ranOn = $this->projection?->ranDates() ?? $this->ranDates($user, $first->date, $today);

        return array_values($trials->map(static fn (PlannedSession $trial): array => [
            'date' => $trial->date->toDateString(),
            'retry' => (bool) ($trial->prescription_race_context['retry'] ?? 0),
            'baseline' => (bool) ($trial->prescription_race_context['baseline'] ?? 0),
            'distance_m' => (int) ($trial->prescription_race_context['distance_m'] ?? TimeTrial::SHORT_DISTANCE_M),
            'skipped' => $trial->skipped || ($trial->date->lt($today) && TimeTrial::countsAsSkipped($trial, isset($ranOn[$trial->date->toDateString()]))),
        ])->all());
    }

    /** @return array<string, true> */
    private function ranDates(User $user, Carbon $from, Carbon $today): array
    {
        /** @var Collection<int, Carbon> $startedAts */
        $startedAts = ActivityDetail::query()->forUser($user->id)
            ->whereBetween('activity_details.start_date_local', [$from->copy()->startOfDay(), $today->copy()->endOfDay()])
            ->pluck('activity_details.start_date_local');

        return array_fill_keys($startedAts->map(static fn (Carbon $startedAt): string => Carbon::parse($startedAt)->toDateString())->all(), true);
    }

    private static function horizonEnd(Carbon $today): Carbon
    {
        return $today->copy()->startOfWeek(Carbon::MONDAY)->addWeeks(Periodizer::HORIZON_WEEKS - 1)->addDays(6);
    }

    /**
     * @param  array{vdot: float, quality_vdot: float, ...}|null  $estimate
     * @return array<int, array{aim_sec: int|null, evidence_dates: list<string>}>
     */
    private function timeTrialReadings(User $user, ?array $estimate, Carbon $currentWeekStart): array
    {
        $from = $currentWeekStart->copy()->subWeeks(TimeTrialSchedule::CADENCE_WEEKS + TimeTrialSchedule::RECENT_EVIDENCE_WEEKS);
        $confirmed = PerformanceEvidence::query()
            ->where('user_id', $user->id)
            ->where('performed_on', '>=', $from->toDateString())
            ->get(['distance_m', 'performed_on'])
            ->toBase()
            ->map(static fn (PerformanceEvidence $evidence): array => ['distance_m' => (float) $evidence->distance_m, 'date' => $evidence->performed_on->toDateString()]);
        $efforts = collect(($this->hardEfforts)($user->id)['efforts'])
            ->filter(static fn (array $effort): bool => $effort['date']->gte($from))
            ->map(static fn (array $effort): array => ['distance_m' => (float) $effort['distance_m'], 'date' => $effort['date']->toDateString()]);
        $done = $confirmed->merge($efforts);

        $readings = [];
        foreach ([TimeTrial::SHORT_DISTANCE_M, TimeTrial::LONG_DISTANCE_M] as $distanceM) {
            $readings[$distanceM] = [
                'aim_sec' => $distanceM === TimeTrial::SHORT_DISTANCE_M && $estimate !== null
                    ? $this->supportedTimeSec(['vdot' => $estimate['quality_vdot']], $distanceM)
                    : $this->supportedTimeSec($estimate, $distanceM),
                'evidence_dates' => array_values($done
                    ->filter(static fn (array $effort): bool => abs($effort['distance_m'] - $distanceM) / $distanceM <= TimeTrial::DISTANCE_TOLERANCE)
                    ->map(static fn (array $effort): string => $effort['date'])->unique()->sort()->all()),
            ];
        }

        return $readings;
    }

    /**
     * @param  Collection<int, WeeklySnapshot>  $weeks
     */
    private static function resumeTrailingMeanKm(?Carbon $raceRevisedAt, Collection $weeks, Carbon $currentWeekStart): ?float
    {
        $recent = $weeks->take(self::RESUME_TRAILING_WEEKS);
        if (!$raceRevisedAt instanceof Carbon || $recent->count() < self::RESUME_MIN_WEEKS) {
            return null;
        }

        return $raceRevisedAt->gte($currentWeekStart->copy()->subWeeks(self::RESUME_TRAILING_WEEKS - 1))
            ? (float) $recent->avg(static fn (WeeklySnapshot $week): float => (float) $week->distance_km)
            : null;
    }

    /** A race whose new date or target is not saved yet counts as revised now. */
    private function raceRevisedAt(RaceGoal $race): ?Carbon
    {
        if ($race->isDirty(['race_date', 'goal_time_sec'])) {
            return Carbon::now();
        }

        return RaceGoalChange::query()
            ->where('race_goal_id', $race->id)
            ->whereIn('kind', [RaceChangeKind::Revised, RaceChangeKind::Postponed])
            ->latest()
            ->first(['id', 'created_at'])
            ?->created_at;
    }

    /**
     * @param array{long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, easy_floor_km: float|null, ...} $baseline
     * @param array{easy: int, marathon: int, threshold: int, interval: int}|null $paces
     * @return array{
     *     pinned: array<string, true>,
     *     settled: array<string, true>,
     *     fixed: array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, duration_minutes?: float, demanding?: bool}>
     * }
     *
     */
    private function fixedPlanDaysIn(User $user, Carbon $weekStart, Carbon $today, Carbon $to, array $baseline, ?array $paces): array
    {
        $todayDay = $today->toDateString();
        $sessions = ($this->plannedSessions)($user->id, $weekStart->toDateString(), $to->toDateString());
        $rows = $sessions->filter(static fn (PlannedSession $session): bool => $session->pinned || $session->skipped || $session->race_moved_ran_km !== null || $session->status !== PlannedSessionStatus::Planned || $session->day() < $todayDay);
        $easyDaysByWeek = $sessions
            ->filter(static fn (PlannedSession $session): bool => $session->session_type === SessionType::Easy && $session->race_moved_ran_km === null)
            ->countBy(static fn (PlannedSession $session): string => $session->weekStartDay());

        $pinned = [];
        $settled = [];
        $fixed = [];
        foreach ($rows as $row) {
            $date = $row->day();
            if ($row->skipped || in_array($row->status, [PlannedSessionStatus::Skip, PlannedSessionStatus::Missed], true) || (($row->race_moved_ran_km !== null || $date < $todayDay) && $row->status === PlannedSessionStatus::Planned)) {
                if ($date >= $todayDay) {
                    $settled[$date] = true;
                    if ($row->pinned) {
                        $pinned[$date] = true;
                    }
                }
                continue;
            }
            if ($date < $todayDay || $row->pinned || $row->status !== PlannedSessionStatus::Planned) {
                $fixed[$date] = $row->status->isCredited()
                    ? EffectiveSession::budgetProfileOf($row)
                    : [
                        'session_type' => $row->session_type,
                        'prescribed_hard_minutes' => $row->prescribed_hard_minutes ?? 0,
                        'prescribed_pace_band' => $row->prescribed_pace_band,
                    ];
                $budgetedType = $fixed[$date]['session_type'];
                if (! array_key_exists('hard_minutes', $fixed[$date])
                    && (($row->status !== PlannedSessionStatus::Planned && $budgetedType->isQuality())
                        || $budgetedType === SessionType::Race
                        || (in_array($budgetedType, [SessionType::Tempo, SessionType::Interval], true) && $row->prescribed_hard_minutes === null))) {
                    $fixed[$date]['hard_minutes'] = null;
                }
                if ($row->status === PlannedSessionStatus::Planned && $paces !== null) {
                    $km = SegmentGenerator::coreKmFor($row->session_type, $easyDaysByWeek->get($row->weekStartDay(), 0), $baseline['long_run_km'], (float) $row->volume_multiplier, $baseline['long_run_cap_km'], $row->race_distance_m === null ? null : (float) $row->race_distance_m, $baseline['long_run_progression_cap_km'], $row->fall_off_tilt, IntensityPrescription::fromSession($row), $baseline['easy_floor_km'], $row->phase);
                    $km = $row->clamped_km === null ? $km : min($km, (float) $row->clamped_km);
                    $prescription = new IntensityPrescription($row->prescribed_hard_minutes ?? 0, $row->prescribed_pace_band, $row->prescribed_pace_sec_per_km ?? ($row->prescribed_pace_band === null ? null : $paces[$row->prescribed_pace_band->value]), null, $row->prescription_race_context);
                    $segments = SegmentGenerator::forPrescription($row->session_type, $row->phase, $km, $paces, $prescription);
                    $fixed[$date]['duration_minutes'] = array_sum(array_map(static fn (SessionSegment $segment): float => $segment->minutes ?? 0.0, $segments));
                    if ($row->eased_pace_sec_per_km !== null) {
                        $fixed[$date] = ['session_type' => SessionType::Easy, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'duration_minutes' => $km * $paces['easy'] / 60];
                    }
                }
            }
            if ($date >= $todayDay) {
                if ($row->pinned) {
                    $pinned[$date] = true;
                }
                if ($row->status !== PlannedSessionStatus::Planned) {
                    $settled[$date] = true;
                }
            }
        }

        return ['pinned' => $pinned, 'settled' => $settled, 'fixed' => $fixed];
    }

    private function lastBuildQualityHardMinutes(User $user, Carbon $today): ?int
    {
        return $this->recentHardSessions($user, $today)
            ->first(static fn (PlannedSession $session): bool => $session->phase === PlanPhase::Build
                && in_array($session->session_type, [SessionType::Tempo, SessionType::Interval], true)
                && ! TimeTrial::isTrial($session->prescription_race_context))
            ?->prescribed_hard_minutes;
    }

    private function lastPeakGoalPaceHardMinutes(User $user, Carbon $today, string $kind): ?int
    {
        return $this->recentHardSessions($user, $today)
            ->first(static fn (PlannedSession $session): bool => $session->phase === PlanPhase::Peak
                && in_array($session->session_type, [SessionType::Tempo, SessionType::Interval], true)
                && IntensityPrescriptionResolver::familyKeyForContext($session->session_type, $session->prescription_race_context) === 'goal_pace'
                && ($session->prescription_race_context['kind'] ?? null) === $kind)
            ?->prescribed_hard_minutes;
    }

    /**
     * The last six weeks' sessions with hard minutes, newest first.
     *
     * @return Collection<int, PlannedSession>
     */
    private function recentHardSessions(User $user, Carbon $today): Collection
    {
        return ($this->plannedSessions)($user->id, $today->copy()->subDays(42)->toDateString(), $today->copy()->subDay()->toDateString())
            ->filter(static fn (PlannedSession $session): bool => ($session->prescribed_hard_minutes ?? 0) > 0)
            ->sortByDesc(static fn (PlannedSession $session): string => $session->day());
    }

    /**
     * The longer of the longest run of the last 30 days and the longest long
     * run this season has prescribed before today, at the size it was graded at.
     *
     * @param  array{long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, easy_floor_km: float|null, ...}  $baseline
     */
    private function longestRunSoFarKm(User $user, Carbon $today, Carbon $seasonStart, array $baseline): float
    {
        $actualKm = (($this->recentLongestRun)($user->id, $today, 30) ?? 0.0) / 1000;
        $prescribedKm = ($this->plannedSessions)($user->id, $seasonStart->toDateString(), $today->copy()->subDay()->toDateString())
            ->filter(static fn (PlannedSession $session): bool => $session->session_type === SessionType::Long)
            ->map(static fn (PlannedSession $session): float => $session->prescribed_km ?? SegmentGenerator::coreKmFor(SessionType::Long, 0, $baseline['long_run_km'], (float) $session->volume_multiplier, $baseline['long_run_cap_km'], null, $baseline['long_run_progression_cap_km'], $session->fall_off_tilt, easyFloorKm: $baseline['easy_floor_km'], phase: $session->phase))
            ->max();

        return max($actualKm, (float) ($prescribedKm ?? 0.0));
    }

    private function lastFastFinishDate(User $user, Carbon $today): ?string
    {
        $since = $today->copy()->subDays(21)->toDateString();

        return $this->recentHardSessions($user, $today)
            ->first(static fn (PlannedSession $session): bool => $session->session_type === SessionType::Long
                && $session->day() >= $since
                && FastFinishLongRun::isFastFinish($session->prescription_race_context))
            ?->day();
    }

    /** @return array<string, array{verdict: IntentVerdict, hard_minutes: int}> */
    private function recentPrescriptions(User $user, Carbon $today): array
    {
        $rows = $this->recentHardSessions($user, $today)
            ->filter(static fn (PlannedSession $session): bool => $session->phase !== PlanPhase::Taper
                && in_array($session->session_type, [SessionType::Tempo, SessionType::Interval, SessionType::Long], true)
                && ($session->intent_evidence['quality_progression'] ?? null) === 'eligible');

        $recent = [];
        foreach ($rows as $row) {
            $key = IntensityPrescriptionResolver::familyKeyForContext($row->session_type, $row->prescription_race_context);
            if (! isset($recent[$key]) && $row->intent_verdict !== null && $row->prescribed_hard_minutes !== null) {
                $recent[$key] = ['verdict' => $row->intent_verdict, 'hard_minutes' => $row->prescribed_hard_minutes];
            }
        }

        return $recent;
    }
}

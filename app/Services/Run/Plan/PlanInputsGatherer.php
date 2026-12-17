<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Metrics\ResolveHardEffortsAction;
use App\Actions\Run\Plan\ResolveActiveRaceAction;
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
    ) {
    }

    public function forUser(User $user, Carbon $today, bool $growAnchor = false): PlanInputs
    {
        $today = $today->copy()->startOfDay();
        $currentWeekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $horizonEnd = $currentWeekStart->copy()->addWeeks(Periodizer::HORIZON_WEEKS - 1)->addDays(6);

        // Keeps the season in lockstep with the plan's own mode: a race
        // set/cleared since the last call, or a self-scaled season's 12-week
        // expiry, both take effect here — see SeasonService's own docblock.
        $season = $this->seasonService->ensureCurrent($user, $today);
        $this->seasonService->releaseHeldIncreases($season, $user, $today);
        if ($growAnchor) {
            $this->seasonService->growAnchor($season, $user, $today);
        }

        $race = ($this->activeRace)($user->id);
        $estimate = $this->vdotEstimator->estimate($user, $today);
        $ambition = $race instanceof RaceGoal ? $this->ambition->assess($user, $race, $today) : null;
        $baseline = $this->baseline->forUser($user, $today);
        $layout = $this->baseline->weekLayout($user, $today);
        $qualitySlot = PlanInputs::holdsQualitySlot($layout['run_days'] === null ? $baseline['sessions_per_week'] : count($layout['run_days']), $layout['two_run_quality_eligible']);
        $trialDistanceM = TimeTrial::distanceFor($race instanceof RaceGoal && $estimate !== null && $qualitySlot ? (float) $race->distance_m : null);
        $paces = $this->paceCalculator->fromVdotResult($estimate);
        ['pinned' => $pinnedDates, 'settled' => $settledDates, 'fixed' => $fixedSessions] = $this->fixedPlanDaysIn($user, $currentWeekStart->copy()->subWeek(), $today, $horizonEnd, $baseline, $paces);
        $actualSessions = self::budgetActuals($this->trainingStress->forUser($user, $today, 14)['sessions']);
        $currentWeekAdaptation = PlanAdaptation::query()
            ->where('user_id', $user->id)
            ->where('week_start', $currentWeekStart->toDateString())
            ->first(['override_kind', 'override_date', 'hard_cap_minutes', 'dropped_quality']);
        $restoredDay = $currentWeekAdaptation?->override_kind === PlanOverrideKind::WeeklyDrop ? $currentWeekAdaptation->override_date : null;
        $refundableDay = in_array($currentWeekAdaptation?->override_kind, [PlanOverrideKind::WeeklyDrop, PlanOverrideKind::BudgetDrop, PlanOverrideKind::HardDayDrop], true) ? $currentWeekAdaptation->override_date : null;
        $weeks = ($this->trailingWeeks)($user->id, $currentWeekStart->copy()->subDay()->toDateString(), 6)
            ->filter(static fn (WeeklySnapshot $week): bool => $week->week_ending->gte($currentWeekStart->copy()->subWeeks(6)));
        $taperWeeksRun = $race instanceof RaceGoal ? $this->taperWeeksRun($user, $currentWeekStart) : 0;
        $taperStart = $currentWeekStart->copy()->subWeeks($taperWeeksRun);

        return new PlanInputs(
            userId: $user->id,
            today: $today,
            seasonStart: $season->starts_at,
            seasonEnd: $season->ends_at,
            recovery: $this->postRaceRecovery($user, $today),
            raceDate: $race?->race_date,
            raceDistanceM: $race instanceof RaceGoal ? (float) $race->distance_m : null,
            sessionsPerWeek: $baseline['sessions_per_week'],
            runDays: $layout['run_days'],
            longRunDay: $layout['long_run_day'],
            adaptation: $this->planAdapter->forWeek($user, $currentWeekStart, $today, $race, $ambition),
            pinnedDates: $pinnedDates,
            // A day that already carries a verdict is the record of what was
            // run, not a slot left to plan.
            settledDates: $settledDates,
            // How long the race will take this athlete, not how far it is: the
            // same 10K is a VO2max event for one runner and a threshold event
            // for another, and only the time the plan trains for can tell them apart.
            projectedRaceSeconds: $layout['projected_race_seconds'],
            volumeFloorKm: $season->volume_floor_km,
            increasesHeld: $season->increases_held,
            raceGoalTimeSec: $ambition?->prescribedTimeSec(),
            paces: $paces,
            longRunBaselineKm: $baseline['long_run_km'],
            longRunCapKm: $baseline['long_run_cap_km'],
            longRunProgressionCapKm: $baseline['long_run_progression_cap_km'],
            easyFloorKm: $baseline['easy_floor_km'],
            recentPrescriptions: $this->recentPrescriptions($user, $today),
            fixedSessions: $fixedSessions,
            actualSessions: $actualSessions,
            twoRunQualityEligible: $layout['two_run_quality_eligible'],
            resumeTrailingMeanKm: $this->resumeTrailingMeanKm($race, $weeks->filter(static fn (WeeklySnapshot $week): bool => $week->week_ending->lt($taperStart)), $currentWeekStart),
            fallOffTilt: $layout['fall_off_tilt'],
            raceAmbitionState: $ambition?->state,
            raceAmbitionGapPct: $ambition?->gapPct,
            raceSteppingStoneTimeSec: $ambition?->steppingStoneTimeSec,
            timeTrialAimSec: $this->supportedTimeSec($estimate, $trialDistanceM),
            timeTrials: $this->timeTrials($user, $season->starts_at->copy()->startOfWeek(Carbon::MONDAY), $today),
            timeTrialEvidenceDates: $this->timeTrialEvidenceDates($user, $trialDistanceM, $currentWeekStart),
            lastBuildQualityHardMinutes: $this->lastBuildQualityHardMinutes($user, $today),
            lastPeakGoalPaceHardMinutes: $race instanceof RaceGoal ? $this->lastPeakGoalPaceHardMinutes($user, $today, GoalPaceWork::kindFor((float) $race->distance_m)) : null,
            raceSupportedTimeSec: $ambition?->supportedTimeSec,
            longestRunSoFarKm: $this->longestRunSoFarKm($user, $today, $season->starts_at, $baseline),
            lastFastFinishDate: $this->lastFastFinishDate($user, $today),
            supportedTenKTimeSec: $this->supportedTimeSec($estimate, 10_000),
            qualityRestored: $restoredDay instanceof Carbon,
            restoredDayOpen: $refundableDay instanceof Carbon && ! $refundableDay->lt($today) && $this->sessionMatcher->activityByDate($user, $refundableDay, $refundableDay) === [],
            lockedHardCapMinutes: $currentWeekAdaptation?->hard_cap_minutes,
            budgetOverrideDate: $currentWeekAdaptation?->override_kind === PlanOverrideKind::BudgetDrop ? $currentWeekAdaptation->override_date?->toDateString() : null,
            hardDayOverrideDate: $currentWeekAdaptation?->override_kind === PlanOverrideKind::HardDayDrop ? $currentWeekAdaptation->override_date?->toDateString() : null,
            droppedQuality: $currentWeekAdaptation?->dropped_quality,
            taperWeeksRun: $taperWeeksRun,
        );
    }

    private function taperWeeksRun(User $user, Carbon $currentWeekStart): int
    {
        $phaseByWeek = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$currentWeekStart->copy()->subWeeks(self::RESUME_TRAILING_WEEKS)->toDateString(), $currentWeekStart->copy()->subDay()->toDateString()])
            ->orderByDesc('date')
            ->get(['date', 'phase'])
            ->mapWithKeys(static fn (PlannedSession $session): array => [$session->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString() => $session->phase]);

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

    /** @return list<array{date: string, retry: bool, skipped: bool}> */
    private function timeTrials(User $user, Carbon $from, Carbon $today): array
    {
        $trials = PlannedSession::query()
            ->where('user_id', $user->id)
            ->where('date', '>=', $from->toDateString())
            ->where('prescription_race_context->kind', TimeTrial::KIND)
            ->where(fn (Builder $query): Builder => $query
                ->where('date', '<', $today->toDateString())
                ->orWhere('pinned', true)
                ->orWhere('skipped', true)
                ->orWhere('status', '!=', PlannedSessionStatus::Planned))
            ->orderBy('date')
            ->get();
        if ($trials->isEmpty()) {
            return [];
        }

        /** @var Collection<int, Carbon> $startedAts */
        $startedAts = ActivityDetail::query()->forUser($user->id)
            ->whereBetween('activity_details.start_date_local', [$trials->first()->date->copy()->startOfDay(), $today->copy()->endOfDay()])
            ->pluck('activity_details.start_date_local');
        $ranOn = $startedAts
            ->mapWithKeys(static fn (Carbon $startedAt): array => [Carbon::parse($startedAt)->toDateString() => true])
            ->all();

        return array_values($trials->map(static fn (PlannedSession $trial): array => [
            'date' => $trial->date->toDateString(),
            'retry' => (bool) ($trial->prescription_race_context['retry'] ?? 0),
            'baseline' => (bool) ($trial->prescription_race_context['baseline'] ?? 0),
            'skipped' => $trial->skipped || ($trial->date->lt($today) && TimeTrial::countsAsSkipped($trial, isset($ranOn[$trial->date->toDateString()]))),
        ])->all());
    }

    /** @return list<string> */
    private function timeTrialEvidenceDates(User $user, int $distanceM, Carbon $currentWeekStart): array
    {
        $from = $currentWeekStart->copy()->subWeeks(TimeTrialSchedule::CADENCE_WEEKS + TimeTrialSchedule::RECENT_EVIDENCE_WEEKS);
        $near = static fn (float $meters): bool => abs($meters - $distanceM) / $distanceM <= TimeTrial::DISTANCE_TOLERANCE;

        $confirmed = PerformanceEvidence::query()
            ->where('user_id', $user->id)
            ->where('performed_on', '>=', $from->toDateString())
            ->get(['distance_m', 'performed_on'])
            ->toBase()
            ->filter(static fn (PerformanceEvidence $evidence): bool => $near((float) $evidence->distance_m))
            ->map(static fn (PerformanceEvidence $evidence): string => $evidence->performed_on->toDateString());
        $efforts = collect(($this->hardEfforts)($user->id)['efforts'])
            ->filter(static fn (array $effort): bool => $effort['date']->gte($from) && $near($effort['distance_m']))
            ->map(static fn (array $effort): string => $effort['date']->toDateString());

        return array_values($confirmed->merge($efforts)->unique()->sort()->all());
    }

    /**
     * @param  Collection<int, WeeklySnapshot>  $weeks
     */
    private function resumeTrailingMeanKm(?RaceGoal $race, Collection $weeks, Carbon $currentWeekStart): ?float
    {
        $recent = $weeks->take(self::RESUME_TRAILING_WEEKS);
        if (!$race instanceof RaceGoal || $recent->count() < self::RESUME_MIN_WEEKS) {
            return null;
        }

        $revised = RaceGoalChange::query()
            ->where('race_goal_id', $race->id)
            ->whereIn('kind', [RaceChangeKind::Revised, RaceChangeKind::Postponed])
            ->where('created_at', '>=', $currentWeekStart->copy()->subWeeks(self::RESUME_TRAILING_WEEKS - 1))
            ->exists();

        return $revised ? (float) $recent->avg(static fn (WeeklySnapshot $week): float => (float) $week->distance_km) : null;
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
        $rows = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$weekStart->toDateString(), $to->toDateString()])
            ->where(fn (Builder $query): Builder => $query
                ->where('pinned', true)
                ->orWhere('skipped', true)
                ->orWhere('status', '!=', PlannedSessionStatus::Planned)
                ->orWhere('date', '<', $today->toDateString()))
            ->orderBy('date')
            ->get(['date', 'pinned', 'skipped', 'status', 'session_type', 'prescribed_hard_minutes', 'prescribed_pace_band', 'prescribed_pace_sec_per_km', 'phase', 'volume_multiplier', 'race_distance_m', 'clamped_km', 'eased_pace_sec_per_km', 'readiness_assessment', 'prescription_race_context', 'intent_evidence', 'fall_off_tilt']);
        $easyDaysByWeek = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$weekStart->toDateString(), $to->toDateString()])
            ->where('session_type', SessionType::Easy)
            ->get(['date'])
            ->countBy(static fn (PlannedSession $session): string => $session->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString());

        $pinned = [];
        $settled = [];
        $fixed = [];
        foreach ($rows as $row) {
            $date = $row->date->toDateString();
            if ($row->skipped || in_array($row->status, [PlannedSessionStatus::Skip, PlannedSessionStatus::Missed], true) || ($row->date->lt($today) && $row->status === PlannedSessionStatus::Planned)) {
                if (! $row->date->lt($today)) {
                    $settled[$date] = true;
                    if ($row->pinned) {
                        $pinned[$date] = true;
                    }
                }
                continue;
            }
            if ($row->date->lt($today) || $row->pinned || $row->status !== PlannedSessionStatus::Planned) {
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
                    $km = SegmentGenerator::coreKmFor($row->session_type, $easyDaysByWeek->get($row->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), 0), $baseline['long_run_km'], (float) $row->volume_multiplier, $baseline['long_run_cap_km'], $row->race_distance_m === null ? null : (float) $row->race_distance_m, $baseline['long_run_progression_cap_km'], $row->fall_off_tilt, IntensityPrescription::fromSession($row), $baseline['easy_floor_km'], $row->phase);
                    $km = $row->clamped_km === null ? $km : min($km, (float) $row->clamped_km);
                    $prescription = new IntensityPrescription($row->prescribed_hard_minutes ?? 0, $row->prescribed_pace_band, $row->prescribed_pace_sec_per_km ?? ($row->prescribed_pace_band === null ? null : $paces[$row->prescribed_pace_band->value]), null, $row->prescription_race_context);
                    $segments = SegmentGenerator::forPrescription($row->session_type, $row->phase, $km, $paces, $prescription);
                    $fixed[$date]['duration_minutes'] = array_sum(array_map(static fn (SessionSegment $segment): float => $segment->minutes ?? 0.0, $segments));
                    if ($row->eased_pace_sec_per_km !== null) {
                        $fixed[$date] = ['session_type' => SessionType::Easy, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'duration_minutes' => $km * $paces['easy'] / 60];
                    }
                }
            }
            if (! $row->date->lt($today)) {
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
        return PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$today->copy()->subDays(42)->toDateString(), $today->copy()->subDay()->toDateString()])
            ->where('phase', PlanPhase::Build)
            ->whereIn('session_type', [SessionType::Tempo, SessionType::Interval])
            ->where('prescribed_hard_minutes', '>', 0)
            ->latest('date')
            ->get(['prescribed_hard_minutes', 'prescription_race_context'])
            ->first(static fn (PlannedSession $session): bool => ! TimeTrial::isTrial($session->prescription_race_context))
            ?->prescribed_hard_minutes;
    }

    private function lastPeakGoalPaceHardMinutes(User $user, Carbon $today, string $kind): ?int
    {
        return PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$today->copy()->subDays(42)->toDateString(), $today->copy()->subDay()->toDateString()])
            ->where('phase', PlanPhase::Peak)
            ->whereIn('session_type', [SessionType::Tempo, SessionType::Interval])
            ->where('prescribed_hard_minutes', '>', 0)
            ->latest('date')
            ->get(['session_type', 'prescribed_hard_minutes', 'prescription_race_context'])
            ->first(static fn (PlannedSession $session): bool => IntensityPrescriptionResolver::familyKeyForContext($session->session_type, $session->prescription_race_context) === 'goal_pace'
                && ($session->prescription_race_context['kind'] ?? null) === $kind)
            ?->prescribed_hard_minutes;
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
        $prescribedKm = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$seasonStart->toDateString(), $today->copy()->subDay()->toDateString()])
            ->where('session_type', SessionType::Long)
            ->get(['phase', 'volume_multiplier', 'fall_off_tilt', 'prescribed_km'])
            ->map(static fn (PlannedSession $session): float => $session->prescribed_km ?? SegmentGenerator::coreKmFor(SessionType::Long, 0, $baseline['long_run_km'], (float) $session->volume_multiplier, $baseline['long_run_cap_km'], null, $baseline['long_run_progression_cap_km'], $session->fall_off_tilt, easyFloorKm: $baseline['easy_floor_km'], phase: $session->phase))
            ->max();

        return max($actualKm, (float) ($prescribedKm ?? 0.0));
    }

    private function lastFastFinishDate(User $user, Carbon $today): ?string
    {
        return PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$today->copy()->subDays(21)->toDateString(), $today->copy()->subDay()->toDateString()])
            ->where('session_type', SessionType::Long)
            ->where('prescribed_hard_minutes', '>', 0)
            ->where('prescription_race_context->kind', FastFinishLongRun::KIND)
            ->latest('date')
            ->first(['date'])
            ?->date->toDateString();
    }

    /** @return array<string, array{verdict: IntentVerdict, hard_minutes: int}> */
    private function recentPrescriptions(User $user, Carbon $today): array
    {
        $rows = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$today->copy()->subDays(42)->toDateString(), $today->copy()->subDay()->toDateString()])
            ->whereIn('session_type', [SessionType::Tempo, SessionType::Interval, SessionType::Long])
            ->where('intent_evidence->quality_progression', 'eligible')
            ->whereNotNull('intent_verdict')
            ->whereNotNull('prescribed_hard_minutes')
            ->where('prescribed_hard_minutes', '>', 0)
            ->latest('date')
            ->get(['session_type', 'intent_verdict', 'prescribed_hard_minutes', 'prescription_race_context']);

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

<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Models\PlanAdaptation;
use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolveWeekAdaptationAction;
use App\Enums\PlannedSessionStatus;
use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Services\Gamification\SeasonPayloadBuilder;
use App\Services\Run\Metrics\ReadinessCeiling;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Assembles every prop the Plan tab renders, so
 * {@see \App\Http\Controllers\PlanController} wires Inertia rather than the
 * plan engine. The readiness clamp and volume redistribution are applied
 * here at render time only — the stored {@see PlannedSession} rows are never
 * mutated by a page load. See `docs/features/plan-periodizer.md`.
 *
 * Bound `scoped()` in AppServiceProvider: the season is memoized because three props want it and
 * `ensureCurrent()` writes.
 *
 * @phpstan-import-type Candidate from RaceOutcomeMatcher
 * @phpstan-import-type Fact from WeekSizeExplainer
 */
final class PlanPageAssembler
{
    private const int LOOKAHEAD_WEEKS = 4;

    private const int RESULT_SHOWN_DAYS = 7;

    private ?Season $season = null;

    /** @var array{km_by_week: array<string, float>, longest_run_km: float}|null */
    private ?array $following = null;

    private bool $followingResolved = false;

    private bool $raceCardResolved = false;

    /** @var array{state: 'set'|'one_more', egregious: bool, hot_days: list<array{date: string, session_type: string, over_cap_minutes: int}>, drop: array{date: string, session_type: string, time_trial: bool, baseline?: bool}|null, blocker: string|null}|null */
    private ?array $outlook = null;

    private bool $outlookResolved = false;

    /** @var array{state: string, race: RaceGoal, days_to_race: int|null}|null */
    private ?array $raceCardRace = null;

    public function __construct(
        private readonly TrainingBaseline $baseline,
        private readonly VdotEstimator $vdotEstimator,
        private readonly TrainingPaceCalculator $paceCalculator,
        private readonly SeasonService $seasonService,
        private readonly SeasonPayloadBuilder $seasonPayloadBuilder,
        private readonly SeasonSummaryBuilder $seasonSummaryBuilder,
        private readonly SessionMatcher $sessionMatcher,
        private readonly ClampVoiceReader $clampVoiceReader,
        private readonly PlanRegenerateCooldown $regenerateCooldown,
        private readonly ResolveActiveRaceAction $activeRace,
        private readonly ResolveWeekAdaptationAction $weekAdaptation,
        private readonly PlanBriefingContext $briefing,
        private readonly CurrentWeekVolumeProjector $volumeProjector,
        private readonly RaceAmbitionAssessor $ambition,
        private readonly RaceOutcomeMatcher $outcomeMatcher,
        private readonly WeekHardBudget $weekHardBudget,
        private readonly NextWeekOutlook $nextWeekOutlook,
        private readonly WeekSizeExplainer $weekSize,
        private readonly PlanForecast $planForecast,
        private readonly LongRunReach $longRunReach,
        private readonly PlanInputsGatherer $gatherer,
        private readonly Periodizer $periodizer,
    ) {
    }

    /**
     * @return array{race_date: string, name: string|null}|null
     */
    public function race(User $user): ?array
    {
        $race = ($this->activeRace)($user->id);

        return $race instanceof RaceGoal ? ['race_date' => $race->race_date->toDateString(), 'name' => $race->name] : null;
    }

    /**
     * Race day, then a race result still to confirm, then race week or a race
     * further ahead, then a result recorded in the last week while no race is
     * set. Null when none of these holds.
     *
     * @return array{state: string, race_id: int, race_date: string, distance_m: int, goal_time_sec: int, name: string|null, days_to_race: int|null, finish_time_sec: int|null}|null
     */
    public function raceCard(User $user, Carbon $today): ?array
    {
        $card = $this->raceCardRace($user, $today);
        if ($card === null) {
            return null;
        }

        $race = $card['race'];

        return [
            'state' => $card['state'],
            'race_id' => $race->id,
            'race_date' => $race->race_date->toDateString(),
            'distance_m' => $race->distance_m,
            'goal_time_sec' => $race->goal_time_sec,
            'name' => $race->name,
            'days_to_race' => $card['days_to_race'],
            'finish_time_sec' => $card['state'] === 'result_recorded' ? $race->finish_time_sec : null,
        ];
    }

    public function raceSupportedTimeSec(User $user, Carbon $today): ?int
    {
        $card = $this->raceCardRace($user, $today);

        return $card !== null && $card['state'] === 'ahead'
            ? $this->ambition->assess($user, $card['race'])->supportedTimeSec
            : null;
    }

    /**
     * @return Candidate|null
     */
    public function raceOutcomeCandidate(User $user, Carbon $today): ?array
    {
        $card = $this->raceCardRace($user, $today);

        return $card !== null && $card['state'] === 'result_pending'
            ? $this->outcomeMatcher->candidates($card['race'])->first()
            : null;
    }

    public function sessionsPerWeek(User $user, Carbon $today): int
    {
        return $this->baseline->forUser($user, $today)['sessions_per_week'];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function season(User $user, Carbon $today): ?array
    {
        $season = $this->currentSeason($user, $today);
        $payload = $this->seasonPayloadBuilder->seasonPayload($user, $season, $today);

        return $payload === null ? null : [...$payload, 'under_ready_line' => $this->seasonService->takeUnderReadyLine($season)];
    }

    /**
     * @return list<array{week_start: string, phase: string, type: string, planned_km: float, eased_from_km: float|null, actual_km: float|null, sessions: int}>
     */
    public function seasonSummary(User $user, Carbon $today): array
    {
        return $this->seasonSummaryBuilder->build($user, $this->currentSeason($user, $today), $today);
    }

    /**
     * What each week ahead will ask for if the athlete follows the plan.
     *
     * @return list<array{week_start: string, km: float}>
     */
    public function forecast(User $user, Carbon $today): array
    {
        $kmByWeek = $this->following($user, $today)['km_by_week'] ?? [];

        return array_map(static fn (string $weekStart, float $km): array => ['week_start' => $weekStart, 'km' => $km], array_keys($kmByWeek), array_values($kmByWeek));
    }

    /**
     * How far the longest run before the race gets, while that falls short of it and the athlete has
     * not chosen to keep the date.
     *
     * @return array{km: float, tapering: bool}|null
     */
    public function longestRun(User $user, Carbon $today): ?array
    {
        $card = $this->raceCardRace($user, $today);

        return $card === null || $card['state'] !== 'ahead' || $card['race']->date_kept_at !== null
            ? null
            : $this->longRunReach->shortfall($user, $this->currentSeason($user, $today), $card['race'], $today, $this->following($user, $today));
    }

    /** @return array{km_by_week: array<string, float>, longest_run_km: float}|null */
    private function following(User $user, Carbon $today): ?array
    {
        if (! $this->followingResolved) {
            $this->followingResolved = true;
            $this->following = $this->planForecast->following($user, $this->currentSeason($user, $today), $today);
        }

        return $this->following;
    }

    public function seasonAdherencePct(User $user, Carbon $today): ?int
    {
        return $this->seasonSummaryBuilder->adherencePct($user, $this->currentSeason($user, $today));
    }

    /**
     * A deload that took the week below the race season's volume floor says
     * so, with the floor it set aside, and a block holding its increases for
     * unscored load says that too.
     *
     * @return array{reason: string, headline: string, detail: string, deload: bool, changed: bool}|null
     */
    public function adaptation(User $user, Carbon $today): ?array
    {
        $adaptation = ($this->weekAdaptation)($user->id, $this->currentWeekStart($today)->toDateString());
        if (!$adaptation instanceof PlanAdaptation) {
            return null;
        }

        $detail = $adaptation->reason->detail(
            $adaptation->adherence_pct,
            $adaptation->stimulus_adherence_pct,
            $adaptation->quality_delta,
        );
        if ($adaptation->volume_floor_km !== null) {
            $detail .= ' that puts it under your usual '.number_format($adaptation->volume_floor_km, 1).' km a week, on purpose.';
        }
        if ($adaptation->increases_held) {
            $detail .= ' the build and the longer long runs wait until your recent runs are scored.';
        }
        if ($adaptation->deferred_time_trial !== null) {
            $detail .= ' '.TimeTrial::deferralNote($adaptation->deferred_time_trial, $adaptation->week_start);
        }

        return [
            'reason' => $adaptation->reason->value,
            'headline' => $adaptation->reason->headline(),
            'detail' => $detail,
            'deload' => $adaptation->deload,
            'changed' => $adaptation->reason->changesWeek()
                || $adaptation->volume_floor_km !== null
                || $adaptation->increases_held
                || $adaptation->deferred_time_trial !== null,
        ];
    }

    /**
     * The session next week loses, or would lose, to this week's hot easy days so far. Null
     * while nothing next week is at stake.
     *
     * @return array{state: 'set'|'one_more', egregious: bool, hot_days: list<array{date: string, session_type: string, over_cap_minutes: int}>, drop: array{date: string, session_type: string, time_trial: bool, baseline?: bool}, blocker: string|null}|null
     */
    public function nextWeek(User $user, Carbon $today): ?array
    {
        if (! $this->outlookResolved) {
            $this->outlookResolved = true;
            $this->outlook = $this->nextWeekOutlook->for($user, $today);
        }

        return $this->outlook === null || $this->outlook['drop'] === null ? null : $this->outlook;
    }

    /**
     * Next week's day that this week's set drop names, as Monday will plan it, with what the drop takes
     * and what keeps it from coming back. Null while no drop is set, or while that day is left as it stands.
     *
     * @param  Collection<int, PlannedSession>  $sessions
     * @return array{day: PlannedSession, drop: array{session_type: string, time_trial: bool, baseline?: bool, why: string, blocker: string|null}}|null
     */
    private function pendingDrop(User $user, Carbon $today, Collection $sessions): ?array
    {
        $outlook = $this->nextWeek($user, $today);
        if ($outlook === null || $outlook['state'] !== NextWeekOutlook::SET) {
            return null;
        }
        $drop = $outlook['drop'];
        $day = $sessions->first(static fn (PlannedSession $s): bool => $s->date->toDateString() === $drop['date'] && QualityOverride::isWorkout($s->session_type));
        $planned = $day === null ? null : $this->periodizer->withNextWeekDropOn($this->gatherer->forUser($user, $today), $day);

        return $planned instanceof PlannedSession ? [
            'day' => $planned,
            'drop' => [
                'session_type' => $drop['session_type'],
                'time_trial' => $drop['time_trial'],
                ...(($drop['baseline'] ?? false) ? ['baseline' => true] : []),
                'why' => count($outlook['hot_days']) === 1 ? NextWeekOutlook::hotDayLine($outlook['hot_days'][0]) : NextWeekOutlook::hotDaysLine($outlook['hot_days']),
                'blocker' => $outlook['blocker'],
            ],
        ] : null;
    }

    /** @return array{line: string, facts: list<Fact>}|null */
    public function weekSize(User $user, Carbon $today): ?array
    {
        $weekSize = $this->weekSize->explain($user, $this->currentSeason($user, $today), $today);

        return $weekSize === null ? null : ['line' => $weekSize['line'], 'facts' => $weekSize['facts']];
    }

    public function regenerateCooldownSeconds(User $user): ?int
    {
        return $this->regenerateCooldown->remaining($user);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function weeks(User $user, Carbon $today): array
    {
        [$rangeStart, $rangeEnd] = $this->weeksRange($today);

        return $this->weeksBetween($user, $today, $rangeStart, $rangeEnd, $today->toDateString());
    }

    /**
     * The recommendation token for one day, rendered in the window the page loads that day with.
     * Null when the date is not a day of the user's plan.
     */
    public function recommendationToken(User $user, Carbon $today, string $date): ?string
    {
        $day = $this->parseDate($date);
        [$rangeStart, $rangeEnd] = $this->weeksRange($today);
        if (! $day instanceof Carbon || $day->gt($rangeEnd)) {
            return null;
        }
        $weekStart = $day->copy()->startOfWeek(Carbon::MONDAY);
        $weeks = $weekStart->gte($rangeStart)
            ? $this->weeksBetween($user, $today, $rangeStart, $rangeEnd, $date, withHardBudget: false)
            : $this->weeksBetween($user, $today, $weekStart, $weekStart->copy()->addDays(6), $date, withHardBudget: false);

        foreach ($weeks as $week) {
            foreach ($week['days'] as $planDay) {
                if ($planDay['date'] === $date) {
                    $token = $planDay['recommendation_token'] ?? null;

                    return is_string($token) ? $token : null;
                }
            }
        }

        return null;
    }

    /**
     * A past week older than {@see weeks()} loads, rendered the same way, for a season row opened on demand.
     *
     * @return array<string, mixed>|null
     */
    public function pastWeek(User $user, Carbon $today, string $weekStart): ?array
    {
        $start = $this->parseDate($weekStart);
        if (! $start instanceof Carbon || ! $start->isMonday()) {
            return null;
        }
        if ($start->gte($this->currentWeekStart($today)->subWeeks(PlanRenderer::HISTORY_WEEKS))) {
            return null;
        }

        return $this->weeksBetween($user, $today, $start, $start->copy()->addDays(6))[0] ?? null;
    }

    /**
     * @return array{Carbon, Carbon}
     */
    private function weeksRange(Carbon $today): array
    {
        $currentWeekStart = $this->currentWeekStart($today);

        return [
            $currentWeekStart->copy()->subWeeks(PlanRenderer::HISTORY_WEEKS),
            $currentWeekStart->copy()->addWeeks(self::LOOKAHEAD_WEEKS)->addDays(6),
        ];
    }

    private function parseDate(string $date): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }
        $parsed = Carbon::createFromFormat('!Y-m-d', $date);

        return $parsed instanceof Carbon && $parsed->toDateString() === $date ? $parsed : null;
    }

    /**
     * @return list<array{week_start: int|string, phase: string, type: string, hard_budget: array{cap_minutes: int, spent_minutes: int, booked_minutes: int, left_minutes: int}|null, days: array<int, array<string, mixed>>}>
     */
    private function weeksBetween(User $user, Carbon $today, Carbon $rangeStart, Carbon $rangeEnd, ?string $tokenDate = null, bool $withHardBudget = true): array
    {
        $currentWeekStart = $this->currentWeekStart($today);

        $ruleRows = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$rangeStart->copy()->subDay()->toDateString(), $rangeEnd->copy()->addDay()->toDateString()])
            ->orderBy('date')
            ->get();
        $ruleRowsByDate = $ruleRows->keyBy(fn (PlannedSession $row): string => $row->date->toDateString());
        $sessions = $ruleRows
            ->filter(fn (PlannedSession $s): bool => $s->date->betweenIncluded($rangeStart, $rangeEnd))
            ->values();
        $pendingDrop = $rangeEnd->gt($currentWeekStart->copy()->addDays(6)) ? $this->pendingDrop($user, $today, $sessions) : null;
        $pendingDropDay = $pendingDrop['day'] ?? null;
        $pendingDropShown = $pendingDrop['drop'] ?? null;
        if ($pendingDropDay instanceof PlannedSession) {
            $sessions = $sessions->map(static fn (PlannedSession $s): PlannedSession => $s->id === $pendingDropDay->id ? $pendingDropDay : $s);
        }

        $sessionsByWeek = $sessions->groupBy(
            fn (PlannedSession $s): string => $s->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
        );
        $currentWeekKey = $currentWeekStart->toDateString();

        $race = ($this->activeRace)($user->id);
        $baselineData = $this->baseline->forUser($user, $today);
        $vdot = $this->vdotEstimator->estimate($user, $today);
        $paces = $this->paceCalculator->fromVdotResult($vdot);
        $easySlowEnd = $this->paceCalculator->easySlowEndFromVdotResult($vdot);
        $briefingContext = $this->briefing->forUser($user, $today, $sessionsByWeek->get($currentWeekKey), $baselineData);
        $loadPending = $briefingContext->historyLoading;
        $ceiling = ReadinessCeiling::from($briefingContext->readinessCeiling);
        $raceDistanceM = $race instanceof RaceGoal ? (float) $race->distance_m : null;

        [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers($sessionsByWeek, $baselineData['self_scaled']);
        $easyDaysByWeek = $sessionsByWeek->map(fn (Collection $weekSessions): int => PlanRenderer::easyDayCount($weekSessions));

        $fallbackVerdicts = $this->fallbackVerdicts($user, $sessions, $today, $baselineData, $multiplierByWeek, $easyDaysByWeek);

        // Readiness clamp: TODAY's row only — a future day's readiness isn't
        // knowable today, so clamping never reaches past this one row.
        $todaySession = $sessions->first(fn (PlannedSession $s): bool => $s->date->isSameDay($today));
        $currentWeekAdaptation = ($this->weekAdaptation)($user->id, $currentWeekKey);
        $overrideWeek = QualityOverride::shownWeek($user, $currentWeekAdaptation);
        $overrideRaceBlocker = QualityOverride::raceBlocker($overrideWeek, $race);
        $overrideTakenOn = QualityOverride::takenOn($overrideWeek, $sessionsByWeek->get($currentWeekKey) ?? collect());
        $raceAlreadyRun = $todaySession?->session_type === SessionType::Race && $briefingContext->ranToday;
        $clamp = ($todaySession !== null && ! $loadPending && ! $raceAlreadyRun && ! QualityOverride::holdsEase($currentWeekAdaptation, $today, $ceiling))
            ? ReadinessClamp::apply(
                IntensityPrescription::runsAs($todaySession),
                $todaySession->phase,
                $todaySession->race_distance_m === null ? $raceDistanceM : (float) $todaySession->race_distance_m,
                $baselineData['long_run_km'],
                $multiplierByWeek[$currentWeekKey] ?? 1.0,
                $baselineData['long_run_cap_km'],
                $paces,
                $ceiling,
                $baselineData['long_run_progression_cap_km'],
                $briefingContext->readinessAssessment['reasons'],
                IntensityPrescription::fromSession($todaySession),
                $baselineData['easy_floor_km'],
            )
            : null;

        // Falls back to the clamp's own templated note when no line has landed
        // yet, so the step-down is never unexplained.
        $clampVoice = EffectiveSession::clampVoiceNeeded($clamp, $todaySession)
            ? $this->clampVoiceReader->clampVoiceFor($user, $today, $briefingContext->historyLoading ? null : $briefingContext->readinessAssessment)
            : null;

        $weekProjection = $this->volumeProjector->project(
            $user,
            $sessionsByWeek->get($currentWeekKey, collect()),
            $rangeStart,
            $today,
            $baselineData['long_run_km'],
            $multiplierByWeek[$currentWeekKey] ?? 1.0,
            $baselineData['long_run_cap_km'],
            $baselineData['long_run_progression_cap_km'],
            $easyDaysByWeek->get($currentWeekKey, 0),
            $baselineData['easy_floor_km'],
            $todaySession,
            $clamp,
        );
        $volumeScaleByDate = $weekProjection['scale_by_date'];
        $activityByDate = $weekProjection['activity_by_date'];
        $ranDates = array_map(strval(...), array_keys($activityByDate));

        $weeks = [];
        foreach ($sessionsByWeek as $weekStartKey => $weekSessions) {
            $weekPhase = $phaseByWeek->get($weekStartKey);
            if ($weekPhase === null) {
                // Built from the same grouping as $sessionsByWeek; this only guards the type.
                throw new LogicException('A grouped week unexpectedly had no phase.');
            }
            $easyDays = $easyDaysByWeek->get($weekStartKey, 0);

            $weeks[] = [
                'week_start' => $weekStartKey,
                'phase' => $weekPhase->value,
                'type' => $weekStartKey < $currentWeekKey ? 'history' : ($weekStartKey === $currentWeekKey ? 'current' : 'lookahead'),
                'hard_budget' => $withHardBudget && $weekStartKey === $currentWeekKey ? $this->weekHardBudget->of($user, $today, $currentWeekAdaptation, $weekSessions, $ranDates) : null,
                'days' => $weekSessions->map(fn (PlannedSession $s): array => [...PlanRenderer::dayPayload(
                    $s,
                    $today,
                    $clamp,
                    $volumeScaleByDate,
                    $raceDistanceM,
                    $easyDays,
                    $baselineData['long_run_km'],
                    $multiplierByWeek[$weekStartKey] ?? 1.0,
                    $baselineData['long_run_cap_km'],
                    $paces,
                    $fallbackVerdicts[$s->date->toDateString()]['status'] ?? $s->status,
                    $activityByDate[$s->date->toDateString()] ?? null,
                    $clampVoice,
                    $race instanceof RaceGoal && $s->date->isSameDay($race->race_date) ? $race->goal_time_sec : null,
                    $baselineData['long_run_progression_cap_km'],
                    $fallbackVerdicts[$s->date->toDateString()]['ran_anyway'] ?? null,
                    $s->date->isSameDay($today) ? $briefingContext->readinessAssessment : null,
                    $user->runnerProfile?->easyHrCapBpm(),
                    includeRecommendationToken: $s->date->toDateString() === $tokenDate,
                    easySlowEndSecPerKm: $easySlowEnd,
                    overrideWeek: $overrideWeek,
                    overrideTakenOn: $overrideTakenOn,
                    overrideRaceBlocker: $overrideRaceBlocker,
                    racePacingPosition: $race instanceof RaceGoal && $s->date->isSameDay($race->race_date) ? $race->pacing_position : null,
                    easyFloorKm: $baselineData['easy_floor_km'],
                ), ...$this->editRules($s, $fallbackVerdicts[$s->date->toDateString()]['status'] ?? $s->status, $ruleRowsByDate, $ranDates, $today), 'made_up_on' => $s->made_up_on?->toDateString(), 'pending_drop' => $s === $pendingDropDay ? $pendingDropShown : null])->all(),
            ];
        }

        return $weeks;
    }

    /**
     * @param  Collection<string, PlannedSession>  $ruleRowsByDate
     * @param  list<string>  $ranDates
     * @return array{actions: array{move: bool, skip: bool, restore: bool}, move_targets: list<string>, move_warnings: array<string, array{beside: string, session_type: string}>}
     */
    private function editRules(PlannedSession $day, PlannedSessionStatus $status, Collection $ruleRowsByDate, array $ranDates, Carbon $today): array
    {
        [$from, $to] = SessionEditRules::window($day->date);
        $fromKey = $from->toDateString();
        $toKey = $to->toDateString();
        $window = $ruleRowsByDate->filter(fn (PlannedSession $row, string $date): bool => $date >= $fromKey && $date <= $toKey)->values();

        return SessionEditRules::rulesFor($day, $status, $window, $ranDates, $today);
    }

    /**
     * @return array{state: string, race: RaceGoal, days_to_race: int|null}|null
     */
    private function raceCardRace(User $user, Carbon $today): ?array
    {
        if ($this->raceCardResolved) {
            return $this->raceCardRace;
        }
        $this->raceCardResolved = true;

        $active = ($this->activeRace)($user->id);
        $daysToRace = $active instanceof RaceGoal ? (int) $today->diffInDays($active->race_date, false) : null;
        if ($active instanceof RaceGoal && $daysToRace === 0) {
            return $this->raceCardRace = ['state' => 'day', 'race' => $active, 'days_to_race' => 0];
        }

        $past = RaceGoal::query()
            ->where('user_id', $user->id)
            ->where('race_date', '<', $today->toDateString())
            ->orderByDesc('race_date')
            ->orderByDesc('id')
            ->first();

        return $this->raceCardRace = match (true) {
            $past?->outcome === RaceOutcome::Pending => ['state' => 'result_pending', 'race' => $past, 'days_to_race' => null],
            $active instanceof RaceGoal && $daysToRace > 0 => ['state' => $active->inRaceWeek($today) ? 'week' : 'ahead', 'race' => $active, 'days_to_race' => $daysToRace],
            !$active instanceof RaceGoal && $past !== null && $this->resultRecentlyRecorded($past, $today) => ['state' => 'result_recorded', 'race' => $past, 'days_to_race' => null],
            default => null,
        };
    }

    private function resultRecentlyRecorded(RaceGoal $race, Carbon $today): bool
    {
        return $race->outcome === RaceOutcome::Confirmed
            && $race->finish_time_sec !== null
            && $race->outcome_recorded_at !== null
            && $race->outcome_recorded_at->copy()->startOfDay()->gt($today->copy()->subDays(self::RESULT_SHOWN_DAYS));
    }

    private function currentSeason(User $user, Carbon $today): Season
    {
        return $this->season ??= $this->seasonService->ensureCurrent($user, $today);
    }

    private function currentWeekStart(Carbon $today): Carbon
    {
        return $today->copy()->startOfWeek(Carbon::MONDAY);
    }

    /**
     * The safety net for past rows the daily `plan:score-compliance` pass hasn't reached yet, plus
     * today, which it never reaches.
     *
     * @param  Collection<int, PlannedSession>  $sessions
     * @param  array{sessions_per_week: int, weekly_volume_km: float, long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, self_scaled: bool, easy_floor_km: float|null}  $baselineData
     * @param  array<string, float>  $multiplierByWeek
     * @param  Collection<string, int>  $easyDaysByWeek
     * @return array<string, array{status: PlannedSessionStatus, score: int|null, ran_anyway: bool}>
     */
    private function fallbackVerdicts(
        User $user,
        Collection $sessions,
        Carbon $today,
        array $baselineData,
        array $multiplierByWeek,
        Collection $easyDaysByWeek,
    ): array {
        $staleSessions = $sessions->filter(
            fn (PlannedSession $s): bool => $s->status === PlannedSessionStatus::Planned && $s->date->lte($today),
        );
        if ($staleSessions->isEmpty()) {
            return [];
        }

        $stalePlannedKm = [];
        $staleExcused = [];
        foreach ($staleSessions as $s) {
            $date = $s->date->toDateString();
            $weekKey = $s->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $stalePlannedKm[$date] = EffectiveSession::of($s, SegmentGenerator::coreKmFor(
                $s->session_type,
                $easyDaysByWeek->get($weekKey, 0),
                $baselineData['long_run_km'],
                $multiplierByWeek[$weekKey] ?? 1.0,
                $baselineData['long_run_cap_km'],
                $s->race_distance_m === null ? null : (float) $s->race_distance_m,
                $baselineData['long_run_progression_cap_km'],
                $s->fall_off_tilt,
                IntensityPrescription::fromSession($s),
                $baselineData['easy_floor_km'],
                $s->phase,
            ))->coreKm;
            $staleExcused[$date] = $s->isExcused();
        }

        return $this->sessionMatcher->scoreRange($user, $stalePlannedKm, $staleExcused, $today);
    }

}

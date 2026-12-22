<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Feedback\ResolveFlaggedSubjectsAction;
use App\Enums\FallOffTilt;
use App\Enums\FeedbackSubject;
use App\Enums\IntentVerdict;
use App\Enums\PaceBand;
use App\Enums\SegmentKey;
use App\Enums\SessionType;
use App\Enums\PlanPhase;
use App\Enums\PlannedSessionStatus;
use App\Enums\PrescriptionReason;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Services\Run\Metrics\DurationFormatter;
use App\Services\Run\Metrics\PaceFormatter;
use App\Services\Run\Metrics\ReadinessCeiling;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The rules every plan surface renders a day by, so {@see PlanPageAssembler},
 * {@see CurrentWeekPlanBuilder}, {@see CurrentWeekKm} and the narrator's planned
 * sessions cannot drift: each week's phase and volume multiplier (read off the
 * row, recomputed only for rows written before it was stamped, see
 * `docs/decisions/the-arc-is-anchored-once.md`), the km a day asks for, and the
 * session, segments and km it shows after an ease, today's clamp and the week's
 * redistribution ({@see self::shownDay()}, {@see self::dayPayload()}).
 *
 * @phpstan-import-type SplitPayload from PlannedSplit
 */
final class PlanRenderer
{
    /**
     * Trailing weeks every caller of {@see self::weekPhasesAndMultipliers()} must load around the
     * weeks it wants: the recompute fallback reads a week's Build ramp off its neighbours.
     */
    public const int HISTORY_WEEKS = 3;

    /**
     * $sessionsByWeek is keyed by week_start (Y-m-d), any order.
     *
     * `$selfScaled` only matters for the recompute fallback: a stamped week already carries its
     * multiplier, so a self-scaled arc's flat ramp is re-derived only for a week predating
     * {@see PlannedSession::$volume_multiplier}.
     *
     * @template TWeek of Collection<int, PlannedSession>
     *
     * @param  Collection<array-key, TWeek>  $sessionsByWeek
     * @return array{0: Collection<string, PlanPhase>, 1: array<string, float>}
     */
    public static function weekPhasesAndMultipliers(Collection $sessionsByWeek, bool $selfScaled): array
    {
        $rowByWeek = $sessionsByWeek->map(fn ($weekSessions): PlannedSession => self::weekRow($weekSessions))->sortKeys();

        $phaseByWeek = $rowByWeek->map(fn (PlannedSession $row): PlanPhase => $row->phase);

        $stamped = [];
        foreach ($rowByWeek as $weekKey => $row) {
            if ($row->volume_multiplier !== null) {
                $stamped[$weekKey] = $row->volume_multiplier;
            }
        }

        // A row written before generation started stamping its own multiplier
        // has none to read, and a window mixing stamped and unstamped weeks
        // cannot be read either way — so the whole window falls back to the
        // recompute, which is what every week used to get.
        $multiplierByWeek = count($stamped) === $phaseByWeek->count()
            ? $stamped
            : array_combine(
                $phaseByWeek->keys()->all(),
                PhaseSchedule::volumeMultipliers(array_values($phaseByWeek->values()->all()), $selfScaled),
            );

        return [$phaseByWeek, $multiplierByWeek];
    }

    /**
     * The row a week reads its phase AND multiplier from, so the two never disagree. A week can hold
     * a stale row from an older generation next to fresh ones; regeneration writes forward to the
     * week's end, so the latest-dated row is the one carrying its most recent decision.
     *
     * @param  Collection<int, PlannedSession>  $weekSessions
     */
    private static function weekRow(Collection $weekSessions): PlannedSession
    {
        $byDate = $weekSessions->sortBy(fn (PlannedSession $s): string => $s->date->toDateString());
        $row = $byDate->last(fn (PlannedSession $s): bool => ! $s->pinned) ?? $byDate->last();
        if ($row === null) {
            // groupBy never produces an empty group; this only guards the type.
            throw new LogicException('A grouped week unexpectedly had no sessions.');
        }

        return $row;
    }

    /**
     * The week's Easy-day count, which {@see SegmentGenerator::coreKmFor()} shares the week's easy
     * volume across; shared so every caller sizes the week's Easy days alike. A day its race moved
     * away from carries its own distance, so it takes no share.
     *
     * @param  Collection<int, PlannedSession>  $weekSessions
     */
    public static function easyDayCount(Collection $weekSessions): int
    {
        return $weekSessions->filter(fn (PlannedSession $s): bool => $s->session_type === SessionType::Easy && $s->race_moved_ran_km === null)->count();
    }

    /**
     * Every session's core km, keyed by date. `$sessions` should include enough trailing history for
     * {@see self::weekPhasesAndMultipliers()}'s ramp to be correct for the earliest week scored.
     *
     * A `Race` day is sized from its own stored `race_distance_m` rather than the training baseline,
     * so it keeps working once its goal is retired.
     *
     * @param  Collection<int, PlannedSession>  $sessions
     * @return array<string, float>  Y-m-d => core km
     */
    public static function plannedKmByDate(Collection $sessions, float $longRunBaselineKm, float|LongRunCap $longRunCapKm, bool $selfScaled, float $longRunProgressionCapKm = INF, ?float $easyFloorKm = null): array
    {
        $sessionsByWeek = $sessions->groupBy(
            fn (PlannedSession $s): string => $s->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
        );
        [, $multiplierByWeek] = self::weekPhasesAndMultipliers($sessionsByWeek, $selfScaled);
        $easyDaysByWeek = $sessionsByWeek->map(
            fn (Collection $weekSessions): int => self::easyDayCount($weekSessions),
        );

        $plannedKmByDate = [];
        foreach ($sessions as $s) {
            $weekKey = $s->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $plannedKmByDate[$s->date->toDateString()] = $s->race_moved_ran_km ?? SegmentGenerator::coreKmFor(
                $s->session_type,
                $easyDaysByWeek->get($weekKey, 0),
                $longRunBaselineKm,
                $multiplierByWeek[$weekKey] ?? 1.0,
                $longRunCapKm,
                self::raceDistanceOf($s),
                $longRunProgressionCapKm,
                $s->fall_off_tilt,
                IntensityPrescription::fromSession($s),
                $easyFloorKm,
                $s->phase,
            );
        }

        return $plannedKmByDate;
    }

    /**
     * What the athlete's level asks of each session before the thirty-minute floors and the 110% cap,
     * with the long run as far past that as the race pulled it and a quality day as long as its session.
     *
     * @param  Collection<int, PlannedSession>  $sessions
     * @param  array{long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, self_scaled: bool, easy_floor_km: float|null, ...}  $baseline  {@see TrainingBaseline::forUser()}
     * @return array<string, float>  Y-m-d => km
     */
    public static function unflooredKmByDate(Collection $sessions, array $baseline): array
    {
        $cap = $baseline['long_run_cap_km'];
        $pulled = self::plannedKmByDate($sessions, $baseline['long_run_km'], $cap, $baseline['self_scaled'], $baseline['long_run_progression_cap_km']);
        $atLevel = self::plannedKmByDate($sessions, $cap->otherDaysBaselineKm ?? $baseline['long_run_km'], $cap, $baseline['self_scaled']);

        $kmByDate = [];
        foreach ($sessions as $session) {
            $date = $session->date->toDateString();
            $sessionKm = SegmentGenerator::sessionKm($session->session_type, $session->phase, IntensityPrescription::fromSession($session), $baseline['easy_floor_km']);
            $kmByDate[$date] = max($atLevel[$date], $pulled[$date], min($sessionKm, $baseline['long_run_progression_cap_km']));
        }

        return $kmByDate;
    }

    /**
     * One session's core km, for a caller holding a single row; looks up its own week's siblings.
     * The plain, unredistributed figure: the current week's shown km come from {@see CurrentWeekKm}.
     */
    public static function coreKmForSession(PlannedSession $session, float $longRunBaselineKm, float|LongRunCap $longRunCapKm, bool $selfScaled, float $longRunProgressionCapKm = INF, ?float $easyFloorKm = null): float
    {
        $weekStart = $session->date->copy()->startOfWeek(Carbon::MONDAY);
        $weekSessions = PlannedSession::query()
            ->where('user_id', $session->user_id)
            ->whereBetween('date', [$weekStart->toDateString(), $weekStart->copy()->addDays(6)->toDateString()])
            ->get();

        return self::plannedKmByDate($weekSessions, $longRunBaselineKm, $longRunCapKm, $selfScaled, $longRunProgressionCapKm, $easyFloorKm)[$session->date->toDateString()]
            ?? SegmentGenerator::coreKmFor($session->session_type, 1, $longRunBaselineKm, 1.0, $longRunCapKm, self::raceDistanceOf($session), $longRunProgressionCapKm, $session->fall_off_tilt, IntensityPrescription::fromSession($session), $easyFloorKm, $session->phase);
    }

    /**
     * The whole outing, and the figure the segments beneath it add up to. An Interval day reports
     * what its reps actually come to; without a VDOT estimate the budget stands in, scaled by a
     * redistributed week's own scale.
     *
     * @param  list<SessionSegment>  $segments  from {@see SegmentGenerator::generate()} for this same day
     */
    public static function sessionDistanceKm(
        array $segments,
        SessionType $sessionType,
        int $easyDays,
        float $longRunKm,
        float $multiplier,
        float|LongRunCap $longRunCapKm,
        ?float $raceDistanceM,
        float $volumeScale = 1.0,
        float $longRunProgressionCapKm = INF,
        ?FallOffTilt $fallOffTilt = null,
        ?float $easyFloorKm = null,
        ?IntensityPrescription $prescription = null,
        ?PlanPhase $phase = null,
    ): float {
        $segmentKm = SegmentGenerator::segmentSumKm($segments);
        if ($segmentKm !== null) {
            return $segmentKm;
        }

        $distanceKm = SegmentGenerator::coreKmFor($sessionType, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $raceDistanceM, $longRunProgressionCapKm, $fallOffTilt, $prescription, $easyFloorKm, $phase) * $volumeScale;
        if ($sessionType === SessionType::Long) {
            $distanceKm = min($distanceKm, SegmentGenerator::longRunCeilingKm($longRunCapKm, $easyFloorKm), $longRunProgressionCapKm);
        }

        return round($distanceKm, 1);
    }

    /**
     * @param array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string, quality_dose?: array{hard_minutes: int, original_hard_minutes: int, pace_band: string, pace_sec_per_km: int|null}|null}|null $clamp  today's advisory ease, which leads the day unless the row is pinned or a race
     * @param  array<string, float>  $volumeScaleByDate  date => scale, from {@see VolumeRedistributor::redistribute()}
     * @param  int  $easyDays  the week's Easy-day count, from {@see self::easyDayCount()}
     * @param  array{easy: int, marathon: int, threshold: int, interval: int}|null  $paces
     * @param  array{km: float, runs: list<array{id: int, km: float, seconds: int|null, started_at: string, avg_hr: int|null}>}|null  $activity  every run logged that day, for the planned-vs-actual bar and the links out
     * @param  ?int  $raceGoalTimeSec  the active race's `goal_time_sec` — what race day is prescribed at
     * @param  ?bool  $ranAnyway  live verdict override for an unscored day; null keeps the row's own stored value
     * @param  array<string, mixed>|null  $readinessAssessment  today's deterministic inputs and reasons
     * @return array<string, mixed>
     */
    public static function dayPayload(
        PlannedSession $s,
        Carbon $today,
        ?array $clamp,
        array $volumeScaleByDate,
        ?float $raceDistanceM,
        int $easyDays,
        float $longRunKm,
        float $multiplier,
        float|LongRunCap $longRunCapKm,
        ?array $paces,
        PlannedSessionStatus $status,
        ?array $activity = null,
        ?string $clampVoice = null,
        ?int $raceGoalTimeSec = null,
        float $longRunProgressionCapKm = INF,
        ?bool $ranAnyway = null,
        ?array $readinessAssessment = null,
        ?int $easyHrCapBpm = null,
        bool $includeRecommendationToken = true,
        ?int $easySlowEndSecPerKm = null,
        ?PlanAdaptation $overrideWeek = null,
        ?string $overrideTakenOn = null,
        ?string $overrideRaceBlocker = null,
        ?int $racePacingPosition = null,
        ?float $easyFloorKm = null,
    ): array {
        $isToday = $s->date->isSameDay($today);
        $volumeScale = $volumeScaleByDate[$s->date->toDateString()] ?? 1.0;
        [
            'readiness_assessment' => $currentReadinessAssessment,
            'readiness_reasons' => $readinessReasons,
            'race_distance_m' => $raceDistanceM,
            'asked_km' => $askedKm,
            'original_asked_km' => $originalAskedKm,
            'effective' => $effective,
            'recorded_reasons' => $recordedReasons,
            'headlines_ease' => $headlinesEase,
            'advisory_clamp' => $advisoryClamp,
            'keeps_prescription' => $keepsPrescription,
            'headlines_advice' => $headlinesAdvice,
            'session_type' => $sessionType,
            'original_pace_sec_per_km' => $originalPaceSecPerKm,
            'fall_off_tilt' => $fallOffTilt,
            'segments' => $segments,
            'distance_km' => $distanceKm,
            'eased_from_km' => $easedFromKm,
        ] = self::shownDay($s, $today, $status, $clamp, $volumeScale, $raceDistanceM, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $paces, $raceGoalTimeSec, $longRunProgressionCapKm, $readinessAssessment, $easyFloorKm);

        $creditedKm = self::creditedKmOf($s, $activity);
        $ranPaceSecPerKm = $status->isCredited() && $sessionType !== SessionType::Rest
            ? SessionMatcher::ranPaceSecPerKmFromRuns(EffectiveSession::settledTypeOf($s), $activity['runs'] ?? [], TimeTrial::of($s) instanceof TimeTrial)
            : null;

        $originalSegments = self::segmentsFor($s, $s->session_type, $s->phase, $raceDistanceM, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $paces, $volumeScale, $raceGoalTimeSec, $longRunProgressionCapKm, $easyFloorKm);
        $shownClamp = $advisoryClamp;
        if ($headlinesEase && $isToday && ! $status->isCredited()) {
            $shownClamp = self::stepDownFromEffective($effective, $paces, $recordedReasons, $s->phase);
        }
        $recommendationToken = $includeRecommendationToken ? app(RecommendationHistory::class)->token($s->user_id, $s->date->toDateString(), [
            'session_type' => $s->session_type->value,
            'phase' => $s->phase->value,
            'hard_minutes' => $s->prescribed_hard_minutes,
            'distance_km' => SegmentGenerator::segmentSumKm($originalSegments) ?? $askedKm,
            'reason' => $s->prescription_reason?->value,
            'segments' => array_map(static fn (SessionSegment $segment): array => $segment->toArray(), $originalSegments),
        ], [
            'session_type' => ($shownClamp['session_type'] ?? $sessionType)->value,
            'distance_km' => $shownClamp['core_km'] ?? $distanceKm,
            'segments' => array_map(static fn (SessionSegment $segment): array => $segment->toArray(), $shownClamp['segments'] ?? $segments),
            'paces' => $paces,
            'skipped' => $s->skipped,
            'reason' => $shownClamp['note'] ?? ($effective->isEased() ? ReadinessClamp::noteFor($s->session_type, $effective->impliedCeiling(), $readinessReasons) : $s->prescription_reason?->value),
            'readiness_assessment' => $effective->isEased() ? $s->readiness_assessment : $currentReadinessAssessment,
        ]) : null;
        $easeAssessment = match (true) {
            $headlinesEase => $s->readiness_assessment,
            $headlinesAdvice => $currentReadinessAssessment,
            default => null,
        };
        $easeCeiling = is_string($easeAssessment['ceiling'] ?? null) ? ReadinessCeiling::tryFrom($easeAssessment['ceiling']) : null;
        $goalPace = self::goalPaceKindOf($s, $sessionType);
        $steppingStone = $goalPace !== null && GoalPaceWork::isSteppingStone($s->prescription_race_context);
        $closesAtGoalPace = $goalPace !== null && GoalPaceWork::finalPaceOf($s->prescription_race_context) !== null;
        $fastFinish = self::fastFinishOf($s, $sessionType);
        $raceLong = self::raceLongOf($s, $sessionType);
        $timeTrial = self::timeTrialOf($s, $sessionType);
        $easedFrom = match (true) {
            $headlinesEase => self::easedFromPayload($effective, $status, $isToday ? $clampVoice : null, $easedFromKm, $recordedReasons),
            $headlinesAdvice && $advisoryClamp !== null => [
                'session_type' => $s->session_type->value,
                'distance_km' => $easedFromKm,
                'voice' => $clampVoice ?? $advisoryClamp['note'],
            ],
            default => null,
        };

        return [
            'id' => $s->id,
            ...($recommendationToken === null ? [] : ['recommendation_token' => $recommendationToken]),
            'date' => $s->date->toDateString(),
            'phase' => $s->phase->value,
            'session_type' => $sessionType->value,
            'segments' => self::segmentsWithRanges($segments, $sessionType === SessionType::Race || TimeTrial::of($s) instanceof TimeTrial, $paces['marathon'] ?? null, $easySlowEndSecPerKm),
            'hr_cap_bpm' => self::heartRateCapOf($sessionType, $segments, $easyHrCapBpm),
            'distance_km' => $distanceKm,
            'asked_km' => $askedKm,
            'pinned' => $s->pinned,
            'skipped' => $s->skipped,
            'status' => $status->value,
            'compliance_score' => $s->compliance_score,
            'prescribed_km' => $s->prescribed_km,
            'ran_anyway' => $ranAnyway ?? $s->ran_anyway,
            'prescription_why' => $easedFrom === null ? self::prescriptionWhyOf($s, $segments) : null,
            'budget_change' => self::budgetChangeOf($s, $segments),
            'fall_off_tilt' => $fallOffTilt?->value,
            'goal_pace' => $goalPace,
            'stepping_stone' => $steppingStone,
            'closes_at_goal_pace' => $closesAtGoalPace,
            'fast_finish' => $fastFinish,
            'race_long' => $raceLong,
            'time_trial' => $timeTrial,
            'pacing' => self::pacingOf($s, $sessionType, $today, $raceDistanceM, $raceGoalTimeSec, $racePacingPosition),
            'purpose' => SessionPurpose::of($sessionType, $segments, $goalPace, $steppingStone, $closesAtGoalPace, $fastFinish, $raceLong, $timeTrial, $timeTrial !== null && TimeTrial::of($s)?->retry === true),
            'advice_note' => $advisoryClamp !== null && $keepsPrescription ? $clampVoice ?? $advisoryClamp['note'] : null,
            'eased_from' => $easedFrom,
            'pace_eased_from' => $effective->isPaceEased() ? [
                'pace_sec_per_km' => $originalPaceSecPerKm,
                'voice' => $status->isCredited() ? null : ReadinessClamp::paceEaseNote($readinessReasons),
            ] : null,
            'credit_note' => self::creditNote($sessionType, $status, $askedKm, $activity),
            'ran_hot' => self::ranHot($s, $status),
            'result_note' => self::resultNote($s, $status, $ranPaceSecPerKm),
            'ran_pace_sec_per_km' => $ranPaceSecPerKm,
            'ran_label' => $status->isCredited() && $sessionType !== SessionType::Rest
                ? DayRanLabel::of(EffectiveSession::settledTypeOf($s), TimeTrial::of($s) instanceof TimeTrial, $s->intent_evidence ?? [], $ranPaceSecPerKm, $segments, $activity['runs'] ?? [])
                : null,
            'actual_km' => $activity['km'] ?? null,
            'credited_km' => $creditedKm,
            'activities' => array_map(
                static fn (array $run): array => ['id' => $run['id'], 'km' => $run['km'], 'seconds' => $run['seconds'], 'started_at' => $run['started_at']],
                $activity['runs'] ?? [],
            ),
            'flagged' => app(ResolveFlaggedSubjectsAction::class)(FeedbackSubject::PlanDay, $s->id),
            'override' => QualityOverride::forDay($s, $today, $status, ($activity['runs'] ?? []) !== [], $overrideWeek, $easeAssessment === null ? null : $shownClamp['note'] ?? null, $easeCeiling, $overrideTakenOn, $overrideRaceBlocker),
            'dropped_from' => QualityOverride::droppedFrom($s, $sessionType, $overrideWeek),
            'hard_day_why' => $s->prescription_reason?->isHardDayCount() === true ? $s->prescription_reason->line() : null,
        ];
    }

    /**
     * Why the plan chose the day's dose, while the segments shown still bear it out. A budget change says it in its own row.
     *
     * @param  list<SessionSegment>  $segments
     */
    private static function prescriptionWhyOf(PlannedSession $session, array $segments): ?string
    {
        $reason = $session->prescription_reason;

        return $reason === null || $session->prescription_budget !== null || $reason->explainsWork() !== (self::hardMinutesShown($segments) !== null)
            ? null
            : $reason->line();
    }

    /**
     * What the weekly hard-minute budget took off a day: the change row and its reason, or null when it left the day alone.
     *
     * @param  list<SessionSegment>  $segments
     * @return array{label: string, from: string, to: string, why: string}|null
     */
    private static function budgetChangeOf(PlannedSession $session, array $segments): ?array
    {
        $budget = $session->prescription_budget;
        if ($budget === null) {
            return null;
        }

        $workMinutes = (int) round(self::hardMinutesShown($segments) ?? 0.0);
        $change = match (true) {
            $session->prescription_reason === PrescriptionReason::NoFastFinishBudget => ['label' => 'finish', 'from' => "{$budget['needed_minutes']} min", 'to' => 'easy'],
            $session->prescription_reason === PrescriptionReason::BudgetSpent => ['label' => 'work', 'from' => "{$budget['needed_minutes']} hard min", 'to' => 'easy'],
            $workMinutes > 0 => ['label' => 'work', 'from' => "{$budget['needed_minutes']} min", 'to' => "{$workMinutes} min"],
            default => null,
        };

        return $change === null ? null : [...$change, 'why' => PrescriptionReason::budgetLine($session->prescription_reason, $budget)];
    }

    /**
     * The minutes shown above Z2, null when the day holds no such work.
     *
     * @param  list<SessionSegment>  $segments
     */
    private static function hardMinutesShown(array $segments): ?float
    {
        $work = array_filter($segments, static fn (SessionSegment $segment): bool => $segment->zone > 'Z2');

        return $work === [] ? null : array_sum(array_map(static fn (SessionSegment $segment): float => (float) $segment->minutes, $work));
    }

    /**
     * The km a day's runs earn it, or null when nothing ran.
     *
     * @param  array{km: float, runs: list<array{id: int, km: float, seconds: int|null, started_at: string, avg_hr: int|null}>}|null  $activity
     */
    public static function creditedKmOf(PlannedSession $s, ?array $activity): ?float
    {
        $longestRunKm = null;
        foreach ($activity['runs'] ?? [] as $run) {
            $longestRunKm = $longestRunKm === null ? $run['km'] : max($longestRunKm, $run['km']);
        }

        return $activity === null || $longestRunKm === null ? null : round(SessionMatcher::creditedKm(EffectiveSession::settledTypeOf($s), [
            'sum' => $activity['km'],
            'longest' => $longestRunKm,
        ], TimeTrial::of($s) instanceof TimeTrial), 1);
    }

    /**
     * The session a day shows and the km it shows, after a recorded ease,
     * today's advisory clamp and the week's redistribution: `distance_km`, and
     * the per-day figure {@see CurrentWeekKm} totals. `eased_from_km` is the
     * distance the day came down from, or null when it did not move.
     *
     * @param  array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string, quality_dose?: array{hard_minutes: int, original_hard_minutes: int, pace_band: string, pace_sec_per_km: int|null}|null}|null  $clamp
     * @param  array{easy: int, marathon: int, threshold: int, interval: int}|null  $paces
     * @param  array<string, mixed>|null  $readinessAssessment  today's deterministic inputs and reasons
     * @return array{readiness_assessment: array<string, mixed>|null, readiness_reasons: list<string>, race_distance_m: float|null, asked_km: float, original_asked_km: float, effective: EffectiveSession, recorded_reasons: list<string>, headlines_ease: bool, advisory_clamp: array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string, quality_dose?: array{hard_minutes: int, original_hard_minutes: int, pace_band: string, pace_sec_per_km: int|null}|null}|null, keeps_prescription: bool, headlines_advice: bool, session_type: SessionType, original_pace_sec_per_km: int|null, fall_off_tilt: FallOffTilt|null, segments: list<SessionSegment>, distance_km: float, eased_from_km: float|null}
     */
    public static function shownDay(
        PlannedSession $s,
        Carbon $today,
        PlannedSessionStatus $status,
        ?array $clamp,
        float $volumeScale,
        ?float $raceDistanceM,
        int $easyDays,
        float $longRunKm,
        float $multiplier,
        float|LongRunCap $longRunCapKm,
        ?array $paces,
        ?int $raceGoalTimeSec,
        float $longRunProgressionCapKm,
        ?array $readinessAssessment,
        ?float $easyFloorKm = null,
    ): array {
        $isToday = $s->date->isSameDay($today);
        $currentReadinessAssessment = $isToday && ! $status->isCredited()
            ? ($readinessAssessment ?? $s->readiness_assessment)
            : $s->readiness_assessment;
        /** @var list<string> $readinessReasons */
        $readinessReasons = $currentReadinessAssessment['reasons'] ?? [];

        // The row's own distance on race day, the active race's everywhere
        // else — where it only ever picks a pace band.
        $raceDistanceM = self::raceDistanceOf($s) ?? $raceDistanceM;
        // The plain, unredistributed ask — what Home's widget shows. Exposed so
        // the Plan page can say why `distance_km` moved, rather than the two
        // screens just disagreeing with no explanation.
        $askedKm = $s->race_moved_ran_km ?? SegmentGenerator::coreKmFor($s->session_type, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $raceDistanceM, $longRunProgressionCapKm, $s->fall_off_tilt, IntensityPrescription::fromSession($s), $easyFloorKm, $s->phase);
        $effective = EffectiveSession::of($s, $askedKm);
        /** @var list<string> $recordedReasons */
        $recordedReasons = $s->readiness_assessment['reasons'] ?? $readinessReasons;
        $headlinesEase = $effective->isEased();
        $advisoryClamp = $isToday && ! $status->isCredited() && ! $headlinesEase ? $clamp : null;
        $keepsPrescription = $s->pinned || $s->session_type === SessionType::Race;
        $headlinesAdvice = $advisoryClamp !== null && ! $keepsPrescription;
        $sessionType = match (true) {
            $headlinesEase => $effective->sessionType,
            $headlinesAdvice => $advisoryClamp['session_type'],
            default => $s->session_type,
        };
        if (! $headlinesEase && ! $headlinesAdvice && IntensityPrescription::isEasyQualityDay($s, $sessionType)) {
            $sessionType = SessionType::Easy;
        }
        $originalPaceSecPerKm = null;
        $originalAskedKm = $askedKm;
        $fallOffTilt = self::shownFallOffTilt($s, $sessionType, $headlinesEase || $headlinesAdvice, $askedKm, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $raceDistanceM, $longRunProgressionCapKm, $easyFloorKm);

        if ($headlinesEase) {
            $segments = self::stepDownFromEffective($effective, $paces, $recordedReasons, $s->phase)['segments'];
            $askedKm = $distanceKm = $effective->coreKm;
        } elseif ($headlinesAdvice) {
            $segments = $advisoryClamp['segments'];
            $askedKm = $distanceKm = $advisoryClamp['core_km'];
        } else {
            // A pace ease keeps type and distance, so generation runs exactly
            // as it would have — the only change is 'easy'/'marathon' swapped
            // for the recorded slow end, which is why type/distance never move.
            $pacesForSegments = $paces;
            if ($effective->easedPaceSecPerKm !== null && $paces !== null) {
                $originalPaceSecPerKm = self::corePaceOf(self::segmentsFor(
                    $s,
                    $sessionType,
                    $s->phase,
                    $raceDistanceM,
                    $easyDays,
                    $longRunKm,
                    $multiplier,
                    $longRunCapKm,
                    $paces,
                    $volumeScale,
                    $raceGoalTimeSec,
                    $longRunProgressionCapKm,
                    $easyFloorKm,
                ));
                $pacesForSegments = [
                    'easy' => $effective->easedPaceSecPerKm,
                    'marathon' => $effective->easedPaceSecPerKm,
                    'threshold' => $paces['threshold'],
                    'interval' => $paces['interval'],
                ];
            }

            $segments = self::segmentsFor(
                $s,
                $sessionType,
                $s->phase,
                $raceDistanceM,
                $easyDays,
                $longRunKm,
                $multiplier,
                $longRunCapKm,
                $pacesForSegments,
                $volumeScale,
                $raceGoalTimeSec,
                $longRunProgressionCapKm,
                $easyFloorKm,
            );
            $distanceKm = self::sessionDistanceKm(
                $segments,
                $sessionType,
                $easyDays,
                $longRunKm,
                $multiplier,
                $longRunCapKm,
                $raceDistanceM,
                $volumeScale,
                $longRunProgressionCapKm,
                $s->fall_off_tilt,
                $easyFloorKm,
                IntensityPrescription::fromSession($s),
                $s->phase,
            );
        }


        return [
            'readiness_assessment' => $currentReadinessAssessment,
            'readiness_reasons' => $readinessReasons,
            'race_distance_m' => $raceDistanceM,
            'asked_km' => $askedKm,
            'original_asked_km' => $originalAskedKm,
            'effective' => $effective,
            'recorded_reasons' => $recordedReasons,
            'headlines_ease' => $headlinesEase,
            'advisory_clamp' => $advisoryClamp,
            'keeps_prescription' => $keepsPrescription,
            'headlines_advice' => $headlinesAdvice,
            'session_type' => $sessionType,
            'original_pace_sec_per_km' => $originalPaceSecPerKm,
            'fall_off_tilt' => $fallOffTilt,
            'segments' => $segments,
            'distance_km' => $distanceKm,
            'eased_from_km' => match (true) {
                $headlinesEase => $effective->distanceHeld() ? null : $effective->easedFromKm,
                $advisoryClamp !== null && $headlinesAdvice => abs($originalAskedKm - $advisoryClamp['core_km']) < 0.05 ? null : $originalAskedKm,
                default => null,
            },
        ];
    }

    /**
     * The heart rate an easy or long run is held under, or null when the
     * athlete's zones are the config default or the session has no easy running.
     *
     * @param  list<SessionSegment>  $segments
     */
    private static function heartRateCapOf(SessionType $shownType, array $segments, ?int $easyHrCapBpm): ?int
    {
        $easyRunning = array_any($segments, static fn (SessionSegment $segment): bool => $segment->paceLabel === PaceBand::Easy);

        return in_array($shownType, [SessionType::Easy, SessionType::Long], true) && $easyRunning ? $easyHrCapBpm : null;
    }

    /** The race whose goal pace the session shown rehearses, or null on any other session. */
    public static function goalPaceKindOf(PlannedSession $s, SessionType $shownType): ?string
    {
        $kind = $s->prescription_race_context['kind'] ?? null;
        if ($shownType !== $s->session_type
            || ! in_array($shownType, [SessionType::Tempo, SessionType::Interval], true)
            || ! GoalPaceWork::isGoalPace($s->prescription_race_context)
            || IntensityPrescription::fromSession($s)?->isEasy() !== false
            || ! is_string($kind)) {
            return null;
        }

        return $kind;
    }

    /**
     * The goal-pace label the plan tools hand a narrator: `stepping_stone`
     * for an unsupported or ambitious goal's stepping-stone pace, with the
     * goal pace an ambitious goal's work closes at, `goal_pace` otherwise.
     *
     * @return array{goal_pace?: string, stepping_stone?: string, closing_goal_pace_formatted?: string}
     */
    public static function goalPaceForNarration(PlannedSession $s, SessionType $shownType): array
    {
        $kind = self::goalPaceKindOf($s, $shownType);
        $finalPace = GoalPaceWork::finalPaceOf($s->prescription_race_context);

        return match (true) {
            $kind === null => [],
            $finalPace !== null => ['stepping_stone' => $kind, 'closing_goal_pace_formatted' => PaceFormatter::format((float) $finalPace)],
            GoalPaceWork::isSteppingStone($s->prescription_race_context) => ['stepping_stone' => $kind],
            default => ['goal_pace' => $kind],
        };
    }

    /**
     * The race and the source of the pace a fast-finish long run's fast
     * block runs at, or null on any other session.
     *
     * @return array{pace_kind: string, pace_source: string}|null
     */
    public static function fastFinishOf(PlannedSession $s, SessionType $shownType): ?array
    {
        $context = $s->prescription_race_context;
        $paceKind = $context['pace_kind'] ?? null;
        $paceSource = $context['pace_source'] ?? null;
        if ($shownType !== $s->session_type
            || $shownType !== SessionType::Long
            || ! FastFinishLongRun::isFastFinish($context)
            || IntensityPrescription::fromSession($s)?->isEasy() !== false
            || ! is_string($paceKind)
            || ! is_string($paceSource)) {
            return null;
        }

        return ['pace_kind' => $paceKind, 'pace_source' => $paceSource];
    }

    /**
     * The fast finish the plan tools hand a narrator: its race, pace source,
     * minutes and pace.
     *
     * @return array{fast_finish?: array{pace_kind: string, pace_source: string, minutes: int, pace_formatted: string|null}}
     */
    public static function fastFinishForNarration(PlannedSession $s, SessionType $shownType): array
    {
        $fastFinish = self::fastFinishOf($s, $shownType);

        return $fastFinish === null ? [] : ['fast_finish' => [
            ...$fastFinish,
            'minutes' => (int) $s->prescribed_hard_minutes,
            'pace_formatted' => $s->prescribed_pace_sec_per_km === null ? null : PaceFormatter::format((float) $s->prescribed_pace_sec_per_km),
        ]];
    }

    /**
     * The source of the pace a marathon race long's work runs at: the goal
     * pace (also when no fitness estimate priced the block), the
     * stepping-stone pace, or the marathon pace the athlete's running
     * supports when that is slower than the goal. Null on any other session.
     *
     * @return array{pace_kind: string, pace_source: string}|null
     */
    public static function raceLongOf(PlannedSession $s, SessionType $shownType): ?array
    {
        $context = $s->prescription_race_context;
        if ($shownType !== $s->session_type
            || $shownType !== SessionType::Long
            || ($context['kind'] ?? null) !== GoalPaceWork::KIND_MARATHON
            || IntensityPrescription::fromSession($s)?->isEasy() !== false) {
            return null;
        }

        $paceSource = match (true) {
            GoalPaceWork::isSteppingStone($context) => FastFinishLongRun::PACE_STEPPING_STONE,
            GoalPaceWork::isGoalPace($context),
            $s->prescribed_pace_sec_per_km === null,
            $s->prescribed_pace_sec_per_km === (int) ($context['goal_pace_sec_per_km'] ?? 0) => FastFinishLongRun::PACE_GOAL,
            default => FastFinishLongRun::PACE_SUPPORTED,
        };

        return ['pace_kind' => GoalPaceWork::KIND_MARATHON, 'pace_source' => $paceSource];
    }

    /**
     * The race long the plan tools hand a narrator: its pace source, minutes
     * and pace.
     *
     * @return array{race_long?: array{pace_kind: string, pace_source: string, minutes: int, pace_formatted: string|null}}
     */
    public static function raceLongForNarration(PlannedSession $s, SessionType $shownType): array
    {
        $raceLong = self::raceLongOf($s, $shownType);

        return $raceLong === null ? [] : ['race_long' => [
            ...$raceLong,
            'minutes' => (int) $s->prescribed_hard_minutes,
            'pace_formatted' => $s->prescribed_pace_sec_per_km === null ? null : PaceFormatter::format((float) $s->prescribed_pace_sec_per_km),
        ]];
    }

    /**
     * The time trial the session shown is, or null on any other session.
     *
     * @return array{distance_m: int, aim_time_sec: int|null}|null
     */
    public static function timeTrialOf(PlannedSession $s, SessionType $shownType): ?array
    {
        $trial = $shownType === $s->session_type ? TimeTrial::of($s) : null;

        return $trial instanceof TimeTrial ? ['distance_m' => $trial->distanceM, 'aim_time_sec' => $trial->aimTimeSec] : null;
    }

    /**
     * A race or time-trial day's per-km splits under its pacing position, the
     * default where the athlete has set none, or null on any other day. A
     * trial also carries every position's splits and whether it still takes a
     * new position: planned, today or later.
     *
     * @return array{position: int, splits: list<SplitPayload>, editable?: bool, by_position?: array<int, list<SplitPayload>>}|null
     */
    public static function pacingOf(PlannedSession $s, SessionType $shownType, Carbon $today, ?float $raceDistanceM, ?int $raceGoalTimeSec, ?int $racePacingPosition): ?array
    {
        $trial = self::timeTrialOf($s, $shownType);
        [$distanceM, $targetSec, $position] = match (true) {
            $trial !== null => [$trial['distance_m'], $trial['aim_time_sec'] ?? 0, $s->pacing_position],
            $shownType === SessionType::Race && $raceDistanceM !== null && $raceGoalTimeSec !== null => [(int) round($raceDistanceM), $raceGoalTimeSec, $racePacingPosition],
            default => [0, 0, null],
        };
        if ($distanceM <= 0 || $targetSec <= 0) {
            return null;
        }

        $position ??= PacingStrategy::DEFAULT_POSITION;
        $pacing = ['position' => $position, 'splits' => self::splitsAt($distanceM, $targetSec, $position)];
        if ($trial === null) {
            return $pacing;
        }

        return [
            ...$pacing,
            'editable' => $s->status === PlannedSessionStatus::Planned && ! $s->date->lt($today),
            'by_position' => self::splitsByPosition($distanceM, $targetSec),
        ];
    }

    /**
     * A pacing plan as a narrator reads it: the strategy by name, its spread
     * as a magnitude, and the km paces formatted, with no signed number.
     *
     * @param  array{position: int, splits: list<SplitPayload>}  $pacing
     * @return array{strategy: string, spread_pct?: float, first_km_pace: string, last_km_pace: string, km_paces: list<string>}
     */
    public static function pacingForNarration(array $pacing): array
    {
        $position = $pacing['position'];
        $kmPaces = array_map(static fn (array $split): string => PaceFormatter::format((float) $split['pace_sec_per_km']), $pacing['splits']);

        return [
            'strategy' => match (true) {
                $position < 0 => 'negative split',
                $position > 0 => 'positive split',
                default => 'even',
            },
            ...($position === 0 ? [] : ['spread_pct' => abs($position) * PacingStrategy::STEP_PERCENT]),
            'first_km_pace' => $kmPaces[0],
            'last_km_pace' => $kmPaces[count($kmPaces) - 1],
            'km_paces' => $kmPaces,
        ];
    }

    /**
     * The pacing plan a narrator reads for a race or time-trial day shown as written, or null on any other day.
     *
     * @return array{strategy: string, spread_pct?: float, first_km_pace: string, last_km_pace: string, km_paces: list<string>}|null
     */
    public static function pacingPlanForNarration(PlannedSession $s, SessionType $shownType, Carbon $today, ?RaceGoal $raceGoal): ?array
    {
        $raceDistanceM = $raceGoal instanceof RaceGoal ? (float) ($s->race_distance_m ?? $raceGoal->distance_m) : null;
        $pacing = self::pacingOf($s, $shownType, $today, $raceDistanceM, $raceGoal?->goal_time_sec, $raceGoal?->pacing_position);

        return $pacing === null ? null : self::pacingForNarration($pacing);
    }

    /**
     * Every pacing position's splits, keyed by position.
     *
     * @return array<int, list<SplitPayload>>
     */
    public static function splitsByPosition(int $distanceM, int $targetSec): array
    {
        $positions = range(-PacingStrategy::MAX_POSITION, PacingStrategy::MAX_POSITION);

        return array_combine($positions, array_map(static fn (int $position): array => self::splitsAt($distanceM, $targetSec, $position), $positions));
    }

    /** @return list<SplitPayload> */
    private static function splitsAt(int $distanceM, int $targetSec, int $position): array
    {
        return array_map(static fn (PlannedSplit $split): array => $split->toArray(), PacingStrategy::splits($distanceM, $targetSec, $position));
    }

    /**
     * @param  array{distance_m: int, aim_time_sec: int|null}  $trial
     * @return array{distance_km: float, aim_time: string|null}
     */
    public static function timeTrialForNarration(array $trial): array
    {
        return ['distance_km' => round($trial['distance_m'] / 1000, 1), 'aim_time' => $trial['aim_time_sec'] === null ? null : DurationFormatter::hms($trial['aim_time_sec'])];
    }

    /**
     * The tilt that shaped the session shown, or null once an ease or a
     * kept-easy dose replaced it, or when the caps left a tilted long run no longer.
     */
    private static function shownFallOffTilt(
        PlannedSession $s,
        SessionType $shownType,
        bool $eased,
        float $askedKm,
        int $easyDays,
        float $longRunKm,
        float $multiplier,
        float|LongRunCap $longRunCapKm,
        ?float $raceDistanceM,
        float $longRunProgressionCapKm,
        ?float $easyFloorKm,
    ): ?FallOffTilt {
        if ($s->fall_off_tilt === null || $eased || $shownType !== $s->session_type) {
            return null;
        }
        if ($shownType === SessionType::Long
            && $askedKm <= SegmentGenerator::coreKmFor($shownType, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $raceDistanceM, $longRunProgressionCapKm, easyFloorKm: $easyFloorKm, phase: $s->phase)) {
            return null;
        }

        return $s->fall_off_tilt;
    }

    /**
     * The stored session laid out as its prescription asks, before any readiness ease.
     *
     * @param array{easy: int, marathon: int, threshold: int, interval: int}|null $paces
     * @return list<SessionSegment>
     */
    public static function segmentsFor(
        PlannedSession $session,
        SessionType $sessionType,
        PlanPhase $phase,
        ?float $raceDistanceM,
        int $easyDays,
        float $longRunKm,
        float $multiplier,
        float|LongRunCap $longRunCapKm,
        ?array $paces,
        float $volumeScale,
        ?int $raceGoalTimeSec,
        float $longRunProgressionCapKm,
        ?float $easyFloorKm,
    ): array {
        if ($session->race_moved_ran_km !== null) {
            return SegmentGenerator::forCoreKm($sessionType, $phase, null, $session->race_moved_ran_km, $paces);
        }

        $prescription = IntensityPrescription::fromSession($session);
        if ($sessionType === SessionType::Easy && IntensityPrescription::isEasyQualityDay($session, $session->session_type)) {
            $km = SegmentGenerator::coreKmFor($session->session_type, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $raceDistanceM, $longRunProgressionCapKm, $session->fall_off_tilt) * $volumeScale;

            return SegmentGenerator::easyBlock(round($km, 1), $paces);
        }
        if (!$prescription instanceof IntensityPrescription || ! $sessionType->isQuality()) {
            return SegmentGenerator::generate($sessionType, $phase, $raceDistanceM, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $paces, $volumeScale, $raceGoalTimeSec, $longRunProgressionCapKm, $session->fall_off_tilt, $easyFloorKm);
        }

        $km = SegmentGenerator::coreKmFor($sessionType, $easyDays, $longRunKm, $multiplier, $longRunCapKm, $raceDistanceM, $longRunProgressionCapKm, $session->fall_off_tilt, $prescription, $easyFloorKm, $phase) * $volumeScale;
        if ($sessionType === SessionType::Long) {
            $km = min($km, SegmentGenerator::longRunCeilingKm($longRunCapKm, $easyFloorKm), $longRunProgressionCapKm);
        }

        return SegmentGenerator::forPrescription($sessionType, $phase, round($km, 1), $paces, $prescription);
    }

    /** The distance a `Race` row stores for itself, and null on every other day. */
    private static function raceDistanceOf(PlannedSession $s): ?float
    {
        return $s->race_distance_m === null ? null : (float) $s->race_distance_m;
    }

    /**
     * What an eased day was eased from, and before credit the line that is the
     * day's voice: the rule-based clamp line, or the templated note for the
     * recorded outcome when the day no longer clamps. A distance that did not move is
     * left out, so an intensity-only ease names the session alone.
     *
     * @return array{session_type: string, distance_km: float|null, voice: string|null}
     * @param list<string> $reasons
     */
    private static function easedFromPayload(EffectiveSession $effective, PlannedSessionStatus $status, ?string $clampVoice, ?float $easedFromKm, array $reasons = []): array
    {
        $original = $effective->easedFromType ?? $effective->sessionType;
        $dose = $effective->qualityDose;

        return [
            'session_type' => $original->value,
            'distance_km' => $easedFromKm,
            'voice' => $status->isCredited() ? null : $clampVoice ?? ($dose === null
                ? ReadinessClamp::noteFor($original, $effective->impliedCeiling(), $reasons)
                : ReadinessClamp::qualityDoseNote($original, $reasons, $dose['hard_minutes'], $dose['original_hard_minutes'], $dose['pace_sec_per_km'])),
        ];
    }

    /**
     * The eased session's type, segments, distance and reason, which lead the day once an ease is recorded.
     *
     * @param  array{easy: int, marathon: int, threshold: int, interval: int}|null  $paces
     * @param list<string> $reasons
     * @return array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string, quality_dose: array{hard_minutes: int, original_hard_minutes: int, pace_band: string, pace_sec_per_km: int|null}|null}
     */
    private static function stepDownFromEffective(EffectiveSession $effective, ?array $paces, array $reasons = [], PlanPhase $phase = PlanPhase::Build): array
    {
        $original = $effective->easedFromType ?? $effective->sessionType;
        $segments = SegmentGenerator::easyBlock($effective->coreKm, $paces);
        $prescription = $effective->qualityPrescription();
        if ($prescription instanceof IntensityPrescription) {
            $segments = SegmentGenerator::forPrescription(
                $effective->sessionType,
                $phase,
                $effective->coreKm,
                $paces,
                $prescription
            );
        }

        return [
            'session_type' => $effective->sessionType,
            'segments' => $segments,
            'core_km' => $effective->coreKm,
            'note' => $effective->qualityDose === null
                ? ReadinessClamp::noteFor($original, $effective->impliedCeiling(), $reasons) ?? ''
                : ReadinessClamp::qualityDoseNote($original, $reasons, $effective->qualityDose['hard_minutes'], $effective->qualityDose['original_hard_minutes'], $effective->qualityDose['pace_sec_per_km']),
            'quality_dose' => $effective->qualityDose,
        ];
    }

    /**
     * The pace of a session's core set — its Main block, or the shared pace
     * every Interval rep runs at. Shared by every payload that shows a single
     * pace figure for a whole session rather than its full segment breakdown.
     *
     * @param  list<SessionSegment>  $segments
     */
    private static function corePaceOf(array $segments): ?int
    {
        foreach ($segments as $segment) {
            if (in_array($segment->key, [SegmentKey::Main, SegmentKey::Interval], true)) {
                return $segment->paceSecPerKm;
            }
        }

        return null;
    }

    /**
     * Why a long day that covered its distance still reads `partial`: the
     * volume arrived in pieces. Only that case has something to explain —
     * every other verdict is already said by its own numbers.
     *
     * @param  array{km: float, runs: list<array{id: int, km: float, seconds: int|null, started_at: string, avg_hr: int|null}>}|null  $activity
     */
    private static function creditNote(SessionType $sessionType, PlannedSessionStatus $status, float $askedKm, ?array $activity): ?string
    {
        if ($sessionType !== SessionType::Long || $status !== PlannedSessionStatus::Partial || $activity === null || $askedKm <= 0.0) {
            return null;
        }

        $longestKm = max(array_map(static fn (array $run): float => $run['km'], $activity['runs']) ?: [0.0]);
        if ($activity['km'] < $askedKm * SessionMatcher::DONE_FRACTION || SessionMatcher::oneRunCarriedTheLongDay($askedKm, $longestKm)) {
            return null;
        }

        return 'the distance was there, but not in one run. a long day is time on feet in one go.';
    }

    /** An overreached day graded on intent rather than distance: it ran too hard, not too far. */
    private static function ranHot(PlannedSession $s, PlannedSessionStatus $status): bool
    {
        return $status === PlannedSessionStatus::Overreached && $s->intent_verdict === IntentVerdict::TooHard
            && ($s->compliance_score === null || $s->compliance_score < (int) round(SessionMatcher::OVERREACHED_FRACTION * 100));
    }

    /**
     * What a run came to against the advice shown, in the grading's own words:
     * an eased session run as written, a strong-concern day run hard, hard work
     * added to an easy day, or an effort the data can't read. Null on a day
     * still to run and on a plain hit or miss, which the status already says.
     */
    private static function resultNote(PlannedSession $s, PlannedSessionStatus $status, ?int $ranPaceSecPerKm): ?string
    {
        if (! $status->isCredited()) {
            return null;
        }

        $evidence = $s->intent_evidence ?? [];

        return match ($s->intent_verdict) {
            IntentVerdict::TooHard => self::clauses(
                IntentOutcome::outcome(IntentVerdict::TooHard, $evidence),
                IntentOutcome::cardDetail(IntentVerdict::TooHard, $evidence, $ranPaceSecPerKm),
            ).self::qualityCost($s, $evidence),
            IntentVerdict::Unknown => IntentOutcome::outcome(IntentVerdict::Unknown, $evidence).', so the day counts its distance only.',
            default => null,
        };
    }

    /** @param  array<string, mixed>  $evidence */
    private static function qualityCost(PlannedSession $s, array $evidence): string
    {
        if (($evidence['basis'] ?? null) !== 'heart_rate' || ! PlanAdapter::isEasyEffort($s)) {
            return '';
        }

        return ($evidence['egregious'] ?? 0) === 1
            ? ' it went far enough over to cost the following week a quality session on its own.'
            : ' two easy days like it in one week cost the following week a quality session.';
    }

    private static function clauses(string $outcome, ?string $detail): string
    {
        return $detail === null ? "{$outcome}." : "{$outcome}; {$detail}.";
    }

    /**
     * @param  list<SessionSegment>  $segments
     * @return list<array{key: string, minutes: float|null, km: float|null, zone: string, pace_label: string, pace_sec_per_km: int|null, pace_range: array{fast_sec_per_km: int, slow_sec_per_km: int}|null}>
     */
    private static function segmentsWithRanges(array $segments, bool $raceEffort, ?int $marathonSecPerKm, ?int $easySlowEndSecPerKm): array
    {
        return array_map(static fn (SessionSegment $segment): array => [
            ...$segment->toArray(),
            'pace_range' => PaceRange::forSegment($segment, $raceEffort, $marathonSecPerKm, $easySlowEndSecPerKm)?->toArray(),
        ], $segments);
    }
}

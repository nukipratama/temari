<?php

declare(strict_types=1);

namespace App\Services\AI\Agent\Tools;

use App\Enums\IngestState;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\DistanceFormatter;
use App\Services\Run\Metrics\PaceFormatter;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Plan\CurrentWeekKm;
use App\Services\Run\Plan\EffectiveSession;
use App\Services\Run\Plan\IntensityPrescription;
use App\Services\Run\Plan\IntentOutcome;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SessionMatcher;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\TrainingBaseline;
use App\Services\Run\Plan\WeekPlanBuilder;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * What the periodizer prescribed over a span, and how the athlete did against it. Bound to the span
 * the calling block is about.
 *
 * `prescribed_km` is written by {@see \App\Services\Run\Plan\ComplianceScorer} when a day is
 * graded, so it is null for every future day and for today until a run earns it: today and the rest
 * of the current week take the session and km the page shows, from {@see CurrentWeekKm}, and later
 * days fall back to the unredistributed core distance.
 */
final class PlanContextTool extends UserTool
{
    public function __construct(
        User $user,
        Carbon $asOf,
        private readonly Carbon $through,
        private readonly TrainingBaseline $baseline,
        private readonly VdotEstimator $vdotEstimator,
        private readonly TrainingPaceCalculator $paceCalculator,
        /** The run the calling block is about, when it is about one run. */
        private readonly ?int $activityId = null,
    ) {
        parent::__construct($user, $asOf);
    }

    public function name(): string
    {
        return 'get_planned_sessions';
    }

    public function description(): string
    {
        return 'What the training plan prescribed over the days this block covers: session type '
            .'(easy/long/tempo/interval/rest/race), training phase, distance in km, and the target '
            .'pace as target_pace_formatted (mm:ss/km, the only form to quote) with target_pace_sec '
            .'(raw seconds, for judging size, never for quoting). For days that have already been '
            .'graded it also returns how the athlete did: status (done/partial/missed/overreached/'
            .'planned), completed_km for the day total, credited_km for the distance used by '
            .'distance_score (the longest run on tempo/interval days, the day total otherwise), '
            .'and distance_score for the '
            .'distance-only percentage, and compliance_score after the intent adjustment, '
            .'this_run_km and runs_that_day, present only when the run this block is about is one of '
            .'several that day: this run\'s own distance and how many runs the day had, while '
            .'completed_km, credited_km, status and intent stay the whole day\'s, '
            .'intent when the day was judged: plain words for whether the session did the job it '
            .'was written for, already decided, so repeat its meaning and never re-judge or label '
            .'it; intent_detail, when present, the numbers behind that verdict, already compared; and ran_anyway true '
            .'when they ran a day they had excused themselves from. overridden true means they chose to run that '
            .'day\'s session as written after the plan eased it for readiness or dropped it after a hard week: '
            .'their call, graded like any other day. skipped true means they excused '
            .'the day. eased_from means '
            .'readiness eased the day: session_type, distance_km and the pace are the eased session '
            .'they are actually doing, and eased_from names the session it replaced (with its distance '
            .'only when that moved), which is context, never the day itself. pace_eased_from means '
            .'readiness eased the day\'s pace only: type and distance are unchanged, target_pace_sec/'
            .'target_pace_formatted are already the eased (slower) pace, and pace_eased_from names the '
            .'pace it replaced. goal_pace, when present, names the race (5k/10k/half/marathon) whose '
            .'goal pace the session rehearses, and the target pace is that goal pace: call it goal-pace '
            .'work, not tempo or intervals. stepping_stone, when present instead, names the race whose '
            .'stepping-stone pace the session rehearses, and the target pace is that stepping-stone pace: '
            .'3% faster than the time their running supports, or their threshold pace when that is faster and the '
            .'goal takes an hour or less, not their goal. Call '
            .'it stepping-stone work, never goal pace, tempo or intervals. closing_goal_pace_formatted, when '
            .'present with stepping_stone, is their goal pace, which the session closes at: its last rep, '
            .'or the last quarter of each block or of its last rep, runs there; say it closes at goal pace. '
            .'fast_finish, when present on a long run, means its last fast_finish.minutes run faster, at '
            .'fast_finish.pace_formatted: the goal pace (pace_source goal), the stepping-stone pace '
            .'(stepping_stone) or the pace their running supports (supported) for the race in '
            .'fast_finish.pace_kind, while the target pace is the easy running before it. Call it a long '
            .'run with a fast finish, and call the pace goal pace only when pace_source is goal. '
            .'race_long, when present on a marathon long run, means race_long.minutes of it run at '
            .'race_long.pace_formatted: the marathon goal pace (pace_source goal), the stepping-stone '
            .'pace (stepping_stone) or the marathon pace their running supports (supported), while the '
            .'target pace is the easy running around it. Call it a long run with goal-pace, stepping-stone '
            .'or marathon-pace work by that source, and call the pace goal pace only when pace_source is goal. '
            .'time_trial, when present, means the day is an all-out time '
            .'trial over time_trial.distance_km after a warmup, aiming around time_trial.aim_time, the '
            .'time their recent fitness points to at that distance, or with no aim when aim_time is null: call it a time trial, not tempo or intervals; it checks '
            .'their fitness so their paces stay honest. pacing_plan, on a race day or a time trial day '
            .'shown as written, is the split strategy the athlete chose (strategy, spread_pct, '
            .'first_km_pace, last_km_pace, km_paces), and a race day\'s target pace is their goal pace. Call this to say what was asked of them, not just what they did. An '
            .'empty list means no plan covers these days.';
    }

    /**
     * The days whose session the athlete chose to run as written. An override
     * whose day was made up follows the session to the day it was made up on,
     * which stays within the same week.
     *
     * @return array<string, int>
     */
    private function overriddenDates(): array
    {
        $overrideDates = array_values(array_filter(PlanAdaptation::query()
            ->where('user_id', $this->user->id)
            ->whereBetween('override_date', [$this->asOf->copy()->subDays(6)->toDateString(), $this->through->copy()->addDays(6)->toDateString()])
            ->get(['override_date'])
            ->map(static fn (PlanAdaptation $adaptation): ?string => $adaptation->override_date?->toDateString())
            ->all()));
        $madeUpOn = PlannedSession::query()
            ->where('user_id', $this->user->id)
            ->whereIn('date', $overrideDates)
            ->whereNotNull('made_up_on')
            ->get(['date', 'made_up_on'])
            ->mapWithKeys(static fn (PlannedSession $session): array => [$session->date->toDateString() => $session->made_up_on?->toDateString()])
            ->all();

        return array_flip(array_map(static fn (string $date): string => $madeUpOn[$date] ?? $date, $overrideDates));
    }

    /** @return array<string, mixed> */
    public function handle(array $arguments): array
    {
        $sessions = PlannedSession::query()
            ->where('user_id', $this->user->id)
            ->whereBetween('date', [$this->asOf->toDateString(), $this->through->toDateString()])
            ->orderBy('date')
            ->get();

        if ($sessions->isEmpty()) {
            return ['days' => []];
        }

        $runDistancesByDate = $this->runDistancesByDate();
        $overriddenDates = $this->overriddenDates();

        $baselineData = $this->baseline->forUser($this->user, $this->asOf);
        $longRunBaselineKm = $baselineData['long_run_km'];
        $longRunCapKm = $baselineData['long_run_cap_km'];
        $longRunProgressionCapKm = $baselineData['long_run_progression_cap_km'];
        $selfScaled = $baselineData['self_scaled'];
        $easyFloorKm = $baselineData['easy_floor_km'];
        $paces = $this->paceCalculator->fromVdotResult($this->vdotEstimator->estimate($this->user, $this->asOf)) ?? [];
        $today = Carbon::today();
        $currentWeekEnd = $today->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();
        $currentWeek = $sessions->contains(static fn (PlannedSession $session): bool => $session->date->toDateString() >= $today->toDateString() && $session->date->toDateString() <= $currentWeekEnd)
            ? app(CurrentWeekKm::class)->forUser($this->user, $today)
            : null;
        $shownKmByDate = $currentWeek['km_by_date'] ?? [];
        $shownTypeByDate = $currentWeek['type_by_date'] ?? [];
        $raceGoalsByDate = $sessions->contains(static fn (PlannedSession $session): bool => $session->session_type === SessionType::Race)
            ? RaceGoal::query()
                ->where('user_id', $this->user->id)
                ->whereBetween('race_date', [$this->asOf->toDateString(), $this->through->toDateString()])
                ->get()
                ->keyBy(static fn (RaceGoal $race): string => $race->race_date->toDateString())
            : collect();

        return [
            'days' => $sessions->map(function (PlannedSession $session) use ($runDistancesByDate, $overriddenDates, $paces, $longRunBaselineKm, $longRunCapKm, $longRunProgressionCapKm, $selfScaled, $easyFloorKm, $shownKmByDate, $today, $shownTypeByDate, $raceGoalsByDate): array {
                $effective = EffectiveSession::of(
                    $session,
                    PlanRenderer::coreKmForSession($session, $longRunBaselineKm, $longRunCapKm, $selfScaled, $longRunProgressionCapKm, $easyFloorKm),
                );
                $shownType = $session->date->lt($today) ? null : ($shownTypeByDate[$session->date->toDateString()] ?? null);
                $sessionType = $shownType ?? (! $effective->isEased() && IntensityPrescription::isEasyQualityDay($session, $effective->sessionType) ? SessionType::Easy : $effective->sessionType);
                $goalPace = PlanRenderer::goalPaceForNarration($session, $sessionType);
                $fastFinish = PlanRenderer::fastFinishForNarration($session, $sessionType);
                $raceLong = PlanRenderer::raceLongForNarration($session, $sessionType);
                $timeTrial = PlanRenderer::timeTrialOf($session, $sessionType);
                $raceGoal = $sessionType === SessionType::Race ? $raceGoalsByDate->get($session->date->toDateString()) : null;
                $raceDistanceM = $raceGoal === null ? null : (float) ($session->race_distance_m ?? $raceGoal->distance_m);
                $pacingPlan = PlanRenderer::pacingPlanForNarration($session, $sessionType, $today, $raceGoal);
                $targetPaceSec = match (true) {
                    $raceGoal !== null => (int) round($raceGoal->goal_time_sec / $raceDistanceM * 1000),
                    $goalPace === [] && $timeTrial === null => self::targetPaceSec($session, $sessionType, $paces),
                    default => $session->prescribed_pace_sec_per_km,
                };
                $easedFrom = $effective->easedFromForNarration();
                $paceEasedFromSec = $effective->isPaceEased() ? $targetPaceSec : null;
                if ($effective->isPaceEased()) {
                    $targetPaceSec = $effective->easedPaceSecPerKm;
                }

                $runDistances = $runDistancesByDate[$session->date->toDateString()] ?? null;

                return [
                    'date' => $session->date->toDateString(),
                    'session_type' => $sessionType->value,
                    ...$goalPace,
                    ...$fastFinish,
                    ...$raceLong,
                    ...($timeTrial === null ? [] : ['time_trial' => PlanRenderer::timeTrialForNarration($timeTrial)]),
                    ...($pacingPlan === null ? [] : ['pacing_plan' => $pacingPlan]),
                    'phase' => $session->phase->value,
                    'distance_km' => match (true) {
                        ! $session->date->lt($today) && isset($shownKmByDate[$session->date->toDateString()]) => $shownKmByDate[$session->date->toDateString()],
                        $session->prescribed_km !== null => round($session->prescribed_km, 1),
                        default => $effective->coreKm,
                    },
                    ...($easedFrom === null ? [] : ['eased_from' => $easedFrom]),
                    'target_pace_sec' => $targetPaceSec,
                    'target_pace_formatted' => $targetPaceSec === null
                        ? null
                        : PaceFormatter::format((float) $targetPaceSec),
                    ...($paceEasedFromSec === null ? [] : ['pace_eased_from' => [
                        'pace_sec' => $paceEasedFromSec,
                        'pace_formatted' => PaceFormatter::format((float) $paceEasedFromSec),
                    ]]),
                    'skipped' => $session->skipped,
                    'status' => $session->status->value,
                    'completed_km' => $runDistances === null ? null : round($runDistances['sum'], 1),
                    ...$this->thisRunShare($runDistances['runs'] ?? []),
                    'credited_km' => $runDistances === null ? null : round(SessionMatcher::creditedKm($session->session_type, $runDistances, TimeTrial::of($session) instanceof TimeTrial), 1),
                    'distance_score' => $session->distance_score,
                    'compliance_score' => $session->compliance_score,
                    'ran_anyway' => $session->ran_anyway,
                    'overridden' => isset($overriddenDates[$session->date->toDateString()]),
                    'intent' => $session->intent_verdict === null
                        ? null
                        : IntentOutcome::outcome($session->intent_verdict, $session->intent_evidence ?? []),
                    'intent_detail' => $session->intent_verdict === null
                        ? null
                        : IntentOutcome::detail(
                            $session->intent_verdict,
                            $session->intent_evidence ?? [],
                            SessionMatcher::ranPaceSecPerKmFromRuns($session->session_type, $runDistances['runs'] ?? [], TimeTrial::of($session) instanceof TimeTrial),
                        ),
                ];
            })->all(),
        ];
    }

    /**
     * @param  list<array{id: int, km: float, seconds: int|null, started_at: string}>  $runs
     * @return array{this_run_km?: float, runs_that_day?: int}
     */
    private function thisRunShare(array $runs): array
    {
        $thisRun = array_find($runs, fn (array $run): bool => $run['id'] === $this->activityId);
        if ($thisRun === null || count($runs) < 2) {
            return [];
        }

        return ['this_run_km' => round($thisRun['km'], 1), 'runs_that_day' => count($runs)];
    }

    /** @return array<string, array{sum: float, longest: float, runs: list<array{id: int, km: float, seconds: int|null, started_at: string}>}> */
    private function runDistancesByDate(): array
    {
        $details = Activity::analyzedJoinConstraint(
            ActivityDetail::query()->join('activities', 'activities.id', '=', 'activity_details.activity_id'),
        )
            ->where('activities.user_id', $this->user->id)
            ->where('activities.ingest_state', IngestState::Detailed->value)
            ->whereNotNull('activity_details.start_date_local')
            ->whereBetween('activity_details.start_date_local', [$this->asOf->copy()->startOfDay(), $this->through->copy()->endOfDay()])
            ->get(['activity_details.activity_id', 'activity_details.start_date_local', 'activity_details.distance', 'activity_details.elapsed_time']);

        $metersByDate = [];
        $runsByDate = [];
        foreach ($details as $detail) {
            $startDateLocal = $detail->getAttribute('start_date_local');
            if ($startDateLocal === null) {
                continue;
            }
            assert(is_string($startDateLocal) || $startDateLocal instanceof CarbonInterface);
            $startedAt = Carbon::parse((string) $startDateLocal);
            $date = $startedAt->toDateString();
            $runsByDate[$date][] = [
                'id' => (int) $detail->activity_id,
                'km' => DistanceFormatter::km((float) $detail->distance),
                'seconds' => $detail->elapsed_time,
                'started_at' => $startedAt->format('H:i'),
            ];

            $metersByDate[$date] = [
                'sum' => ($metersByDate[$date]['sum'] ?? 0.0) + (float) $detail->distance,
                'longest' => max($metersByDate[$date]['longest'] ?? 0.0, (float) $detail->distance),
            ];
        }

        $byDate = [];
        foreach ($metersByDate as $date => $distances) {
            $byDate[$date] = [
                'sum' => DistanceFormatter::km($distances['sum']),
                'longest' => DistanceFormatter::km($distances['longest']),
                'runs' => $runsByDate[$date],
            ];
        }

        return $byDate;
    }

    /**
     * Mirrors {@see SegmentGenerator::raceSegments()}: a race short of marathon
     * distance is raced at threshold effort, not marathon effort.
     *
     * @param  array<string, int|null>  $paces  Empty until the athlete's PR history can estimate a VDOT.
     */
    private static function targetPaceSec(PlannedSession $session, SessionType $sessionType, array $paces): ?int
    {
        return match ($sessionType) {
            SessionType::Easy, SessionType::Long => $paces['easy'] ?? null,
            SessionType::Tempo => $paces['threshold'] ?? null,
            SessionType::Interval => $paces['interval'] ?? null,
            SessionType::Race => WeekPlanBuilder::isMarathonDistance(
                $session->race_distance_m === null ? null : (float) $session->race_distance_m
            ) ? $paces['marathon'] ?? null : $paces['threshold'] ?? null,
            SessionType::Rest => null,
        };
    }
}

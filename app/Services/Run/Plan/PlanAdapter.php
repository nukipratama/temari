<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Enums\AdaptationReason;
use App\Enums\IntentVerdict;
use App\Enums\PlannedSessionStatus;
use App\Enums\RaceAmbitionState;
use App\Enums\SessionType;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\RiegelProjector;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Decides what the periodizer should do differently this week given what
 * actually happened last week and how the race projection compares to the
 * goal time. Rules own every number, the same as the rest of the plan engine.
 *
 * Priority is adherence first: a missed-week deload wins over how the week was run, and both win
 * over race-pace feedback. The race-pace arm is the only one that moves prescribed work in either
 * direction; the rest only ever reduce.
 */
final readonly class PlanAdapter
{
    /** Below this share of the week's prescription completed, last week counts as a re-entry, not a catch-up. */
    public const float MISSED_WEEK_ADHERENCE = 0.50;

    /** One ragged day is a bad morning. This many is how the week was run. */
    public const int RAGGED_DAYS_MIN = 2;

    /** Number of settled weeks that can contribute to a repeated-stimulus reduction. */
    public const int STIMULUS_HISTORY_WEEKS = 3;

    /** A projection faster than the goal time by more than this fraction reads ahead of pace. */
    public const float RACE_GAP_MARGIN = 0.02;

    public function __construct(
        private RiegelProjector $riegelProjector,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ?PlanProjection $projection = null,
    ) {
    }

    /** The same rules reading a projection. */
    public function reading(PlanProjection $projection): self
    {
        return new self($this->riegelProjector, $projection->sessions, $projection);
    }

    /**
     * Gathers this athlete's live signals and runs them through
     * {@see self::decide()}.
     *
     * @return array{reason: AdaptationReason, deload: bool, quality_delta: int, adherence_pct: int, stimulus_adherence_pct: int}
     */
    public function forWeek(User $user, Carbon $weekStart, Carbon $today, ?RaceGoal $race, ?RaceAmbition $ambition = null): array
    {
        $execution = $this->weekExecution($user, $weekStart->copy()->subWeek());
        $currentStimulus = $this->currentWeekStimulus($user, $weekStart, $today);
        $stimulus = $currentStimulus['sessions'] > 0
            ? $currentStimulus
            : $this->previousWeekStimulus($user, $weekStart);

        return self::decide(
            $this->previousWeekAdherencePct($user, $weekStart),
            $stimulus['adherence_pct'],
            $stimulus['misses'],
            $stimulus['reduction_misses'],
            $execution['ragged'],
            $execution['egregious_easy'],
            $this->raceGapRatio($user, $race, $ambition),
        );
    }

    /**
     * @param  int  $adherencePct  average of last week's persisted per-day distance_score (Rest/Planned/Skip days excluded, each day capped at 100 before averaging — an overreached day can't paper over a missed one)
     * @param  int  $stimulusAdherencePct  percentage of judgeable key sessions whose stimulus landed
     * @param  int  $stimulusMisses  judgeable key sessions whose stimulus was missed
     * @param  int  $stimulusMissesInWindow  missed key sessions across the settled three-week window
     * @param  int  $raggedDays  days last week whose runs came in harder than the day was written for
     * @param  int  $egregiousEasyDays  of those, easy-effort days so far over the heart-rate cap that one is the whole verdict
     * @param  float|null  $raceGapRatio  projected finish / goal time; only a reading inside the goal is named, and it changes no work
     * @return array{reason: AdaptationReason, deload: bool, quality_delta: int, adherence_pct: int, stimulus_adherence_pct: int}
     */
    public static function decide(
        int $adherencePct,
        int $stimulusAdherencePct,
        int $stimulusMisses,
        int $stimulusMissesInWindow,
        int $raggedDays,
        int $egregiousEasyDays,
        ?float $raceGapRatio,
    ): array {
        $reason = self::reasonFor($adherencePct, $stimulusMisses, $raggedDays, $egregiousEasyDays, $raceGapRatio);

        return [
            'reason' => $reason,
            'deload' => $reason->isDeload(),
            'quality_delta' => match ($reason) {
                AdaptationReason::RanTooHard => -1,
                AdaptationReason::MissedStimulus => self::stimulusNeedsReduction($stimulusMissesInWindow) ? -1 : 0,
                default => 0,
            },
            'adherence_pct' => min(100, max(0, $adherencePct)),
            'stimulus_adherence_pct' => min(100, max(0, $stimulusAdherencePct)),
        ];
    }

    private static function reasonFor(
        int $adherencePct,
        int $stimulusMisses,
        int $raggedDays,
        int $egregiousEasyDays,
        ?float $raceGapRatio,
    ): AdaptationReason {
        if ($adherencePct / 100 < self::MISSED_WEEK_ADHERENCE) {
            return AdaptationReason::MissedWeek;
        }
        if (self::ranTooHard($raggedDays, $egregiousEasyDays)) {
            return AdaptationReason::RanTooHard;
        }
        if ($stimulusMisses > 0) {
            return AdaptationReason::MissedStimulus;
        }
        return $raceGapRatio !== null && $raceGapRatio < 1.0 - self::RACE_GAP_MARGIN
            ? AdaptationReason::AheadOfRacePace
            : AdaptationReason::Steady;
    }

    public static function ranTooHard(int $raggedDays, int $egregiousEasyDays): bool
    {
        return $egregiousEasyDays >= 1 || $raggedDays >= self::RAGGED_DAYS_MIN;
    }

    private static function stimulusNeedsReduction(int $misses): bool
    {
        return $misses >= 2;
    }

    /**
     * Average of last week's persisted per-day `distance_score`, each day capped at 100 before
     * averaging. Distance alone, never the intent-widened `compliance_score`. Rest/still-`Planned`/
     * `Skip` days are excluded; no scoreable days at all reads as perfect adherence.
     */
    private function previousWeekAdherencePct(User $user, Carbon $weekStart): int
    {
        [$previousStart, $previousEnd] = self::previousWeekBounds($weekStart);
        $scores = ($this->plannedSessions)($user->id, $previousStart->toDateString(), $previousEnd->toDateString())
            ->reject(static fn (PlannedSession $session): bool => $session->distance_score === null || in_array($session->status, [PlannedSessionStatus::Planned, PlannedSessionStatus::Skip], true))
            ->map(static fn (PlannedSession $session): int => min(100, (int) $session->distance_score));

        if ($scores->isEmpty()) {
            return 100;
        }

        return (int) round($scores->avg() ?? 100.0);
    }

    /**
     * Key sessions are the sessions whose intent verdict says whether the
     * prescribed work landed. Unknown and unscored rows are missing evidence,
     * not missed work; TooHard still means the stimulus happened and remains
     * visible to the existing ran-too-hard arm.
     *
     * @return array{adherence_pct: int, misses: int, sessions: int, reduction_misses: int}
     */
    private function previousWeekStimulus(User $user, Carbon $weekStart): array
    {
        [$previousStart, $previousEnd] = self::previousWeekBounds($weekStart);
        $rows = $this->settledStimulusRows($user, $previousStart, $previousEnd);
        $windowRows = $this->settledStimulusRows(
            $user,
            $previousStart->copy()->subWeeks(self::STIMULUS_HISTORY_WEEKS - 1),
            $previousEnd,
        );

        $sessions = $rows->count();
        $misses = $rows->where('intent_verdict', IntentVerdict::Missed)->count();
        $successful = $sessions - $misses;

        return [
            'adherence_pct' => $sessions === 0 ? 100 : (int) round($successful / $sessions * 100),
            'misses' => $misses,
            'sessions' => $sessions,
            'reduction_misses' => $windowRows->where('intent_verdict', IntentVerdict::Missed)->count(),
        ];
    }

    /**
     * Settled key sessions from the current week, excluding today because the
     * day is still open and a miss cannot be decided until it closes.
     *
     * @return array{adherence_pct: int, misses: int, sessions: int, reduction_misses: int}
     */
    private function currentWeekStimulus(User $user, Carbon $weekStart, Carbon $today): array
    {
        $end = $today->copy()->subDay();
        $weekEnd = $weekStart->copy()->addDays(6);
        if ($end->gt($weekEnd)) {
            $end = $weekEnd;
        }
        if ($end->lt($weekStart)) {
            return ['adherence_pct' => 100, 'misses' => 0, 'sessions' => 0, 'reduction_misses' => 0];
        }

        $rows = $this->settledStimulusRows($user, $weekStart, $end);
        $windowRows = $this->settledStimulusRows(
            $user,
            $weekStart->copy()->subWeeks(self::STIMULUS_HISTORY_WEEKS - 1),
            $end,
        );
        $sessions = $rows->count();
        $misses = $rows->where('intent_verdict', IntentVerdict::Missed)->count();

        return [
            'adherence_pct' => $sessions === 0 ? 100 : (int) round(($sessions - $misses) / $sessions * 100),
            'misses' => $misses,
            'sessions' => $sessions,
            'reduction_misses' => $windowRows->where('intent_verdict', IntentVerdict::Missed)->count(),
        ];
    }

    /**
     * @return Collection<int, PlannedSession>
     */
    private function settledStimulusRows(User $user, Carbon $from, Carbon $to): Collection
    {
        return ($this->plannedSessions)($user->id, $from->toDateString(), $to->toDateString())
            ->filter(static fn (PlannedSession $session): bool => in_array($session->session_type, [SessionType::Long, SessionType::Tempo, SessionType::Interval], true)
                && $session->status->isCredited()
                && ($session->intent_evidence['quality_progression'] ?? null) === 'eligible'
                && in_array($session->intent_verdict, [IntentVerdict::Hit, IntentVerdict::Missed, IntentVerdict::TooHard], true));
    }

    /**
     * {@see self::executionBetween()} over the week from `$weekStart`.
     *
     * @return array{ragged: int, egregious_easy: int, hot_days: list<array{date: string, session_type: string, over_cap_minutes: int}>}
     */
    public function weekExecution(User $user, Carbon $weekStart): array
    {
        $read = fn (): array => $this->executionBetween($user, $weekStart, $weekStart->copy()->addDays(6));

        return $this->projection instanceof PlanProjection ? $this->projection->executionFrom($weekStart, $read) : $read();
    }

    /**
     * How the days from $start to $end were run, as counts of easy-effort days, `Easy` days and
     * `Long` days with no marathon-pace block, whose runs held more time over
     * the heart-rate cap than {@see EasyEffort::tooHard()} allows. The
     * `egregious_easy` count is the subset past {@see EasyEffort::egregious()},
     * far enough for one day to speak for the week. Steady-segment decoupling
     * is descriptive and never read here.
     *
     * A day counts once however many runs it holds. A run carrying no heart-rate stream reads as no
     * signal rather than as a clean day.
     *
     * `hot_days` names each counted day, in date order, with its minutes over the cap.
     *
     * @return array{ragged: int, egregious_easy: int, hot_days: list<array{date: string, session_type: string, over_cap_minutes: int}>}
     */
    public function executionBetween(User $user, Carbon $start, Carbon $end): array
    {
        $easyEffortTypes = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get(['date', 'session_type', 'clamped_km', 'eased_pace_sec_per_km', 'readiness_assessment', 'prescribed_hard_minutes', 'prescribed_pace_band', 'prescribed_pace_sec_per_km', 'prescription_race_context', 'intent_evidence'])
            ->filter(static fn (PlannedSession $session): bool => self::isEasyEffort($session))
            ->mapWithKeys(static fn (PlannedSession $session): array => [$session->date->toDateString() => EffectiveSession::settledTypeOf($session)->value]);

        if ($easyEffortTypes->isEmpty()) {
            return ['ragged' => 0, 'egregious_easy' => 0, 'hot_days' => []];
        }

        $runsByDate = ActivityDetail::query()
            ->forUser($user->id)
            ->whereNotNull('start_date_local')
            ->whereBetween('start_date_local', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->get(['activity_details.id', 'start_date_local', 'moving_time', 'elapsed_time', 'stream_summary'])
            ->groupBy(static fn (ActivityDetail $detail): string => (string) $detail->start_date_local?->toDateString());

        $ragged = 0;
        $egregiousEasy = 0;
        $hotDays = [];
        foreach ($runsByDate->sortKeys() as $date => $runs) {
            $effort = $easyEffortTypes->has($date) ? EasyEffort::of($runs->all()) : null;
            if ($effort?->tooHard() === true) {
                $ragged++;
                $hotDays[] = ['date' => (string) $date, 'session_type' => (string) $easyEffortTypes->get($date), 'over_cap_minutes' => (int) round($effort->overCapMinutes())];
            }
            if ($effort?->egregious() === true) {
                $egregiousEasy++;
            }
        }

        return [
            'ragged' => $ragged,
            'egregious_easy' => $egregiousEasy,
            'hot_days' => $hotDays,
        ];
    }

    public static function isEasyEffort(PlannedSession $session): bool
    {
        return match (EffectiveSession::settledTypeOf($session)) {
            SessionType::Easy => true,
            SessionType::Long => $session->prescribed_hard_minutes === null || $session->prescribed_hard_minutes === 0 || $session->prescribed_pace_band === null,
            default => false,
        };
    }

    /**
     * @return array{0: Carbon, 1: Carbon} last week's [start, end] dates
     */
    private static function previousWeekBounds(Carbon $weekStart): array
    {
        $previousStart = $weekStart->copy()->subWeek();

        return [$previousStart, $previousStart->copy()->addDays(6)];
    }

    private function raceGapRatio(User $user, ?RaceGoal $race, ?RaceAmbition $ambition): ?float
    {
        if (!$race instanceof RaceGoal || $race->goal_time_sec <= 0 || $ambition?->state === RaceAmbitionState::Unsupported) {
            return null;
        }

        $projection = $this->riegelProjector->project($user, (float) $race->distance_m);

        return $projection === null ? null : $projection['predicted_sec'] / $race->goal_time_sec;
    }
}

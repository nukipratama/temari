<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\RaceAmbitionState;
use App\Enums\RaceSupport;
use App\Enums\SessionType;
use Illuminate\Support\Carbon;

/**
 * The race-pace rehearsal one quality session a week becomes in the last
 * weeks before a race, at the goal pace, or at the stepping-stone pace for
 * an unsupported or ambitious goal, an ambitious one ending on a work unit at
 * the goal pace. See `docs/decisions/goal-pace-work-in-the-last-weeks.md`.
 */
final readonly class GoalPaceWork
{
    public const int SHORT_RACE_WINDOW_WEEKS = 6;

    public const int LONG_RACE_WINDOW_WEEKS = 8;

    public const float SHORT_RACE_MAX_M = 10_000.0;

    public const float FIVE_K_MAX_M = 5_000.0;

    public const string KIND_5K = '5k';

    public const string KIND_10K = '10k';

    public const string KIND_HALF = 'half';

    public const string KIND_MARATHON = 'marathon';

    public const float CLOSING_SHARE = 0.25;

    public const int MIN_REPS_FOR_A_GOAL_PACE_REP = 4;

    private const array BANDS = [RaceAmbitionState::OnTrack, RaceAmbitionState::Ambitious, RaceAmbitionState::Unsupported];

    private const array STEPPING_STONE_BANDS = [RaceAmbitionState::Ambitious, RaceAmbitionState::Unsupported];

    private const array PHASES = [PlanPhase::Build, PlanPhase::Peak, PlanPhase::Taper];

    public function __construct(
        public string $kind,
        public int $distanceM,
        public int $goalPaceSecPerKm,
        public RaceAmbitionState $band,
        public ?int $finalPaceSecPerKm = null,
        public ?int $repMinutes = null,
    ) {
    }

    public static function forWeek(PlanInputs $inputs, Carbon $weekStart, PlanPhase $phase): ?self
    {
        $distanceM = $inputs->raceDistanceM;
        $goalPace = $distanceM === null || $inputs->raceGoalTimeSec === null || $inputs->raceGoalTimeSec <= 0
            ? null
            : (int) round($inputs->raceGoalTimeSec / ($distanceM / 1000));
        $workPace = in_array($inputs->raceAmbitionState, self::STEPPING_STONE_BANDS, true)
            ? $inputs->raceSteppingStonePaceSecPerKm
            : $goalPace;
        if (!$inputs->raceDate instanceof Carbon || $distanceM === null || $workPace === null
            || ! RaceSupport::forDistance($distanceM)->dedicatedPreparation()
            || ! in_array($inputs->raceAmbitionState, self::BANDS, true)
            || ($inputs->raceAmbitionGapPct ?? 0.0) < -RaceAmbitionAssessor::ON_TRACK_WITHIN * 100
            || ! in_array($phase, self::PHASES, true)
            || ! self::inWindow($weekStart, $inputs->raceDate, $distanceM)) {
            return null;
        }

        return new self(
            self::kindFor($distanceM),
            (int) round($distanceM),
            $workPace,
            $inputs->raceAmbitionState,
            $inputs->raceAmbitionState === RaceAmbitionState::Ambitious && $goalPace !== null && $goalPace < $workPace ? $goalPace : null,
            $phase === PlanPhase::Taper && self::formFor(self::kindFor($distanceM)) === SessionType::Interval
                ? SegmentGenerator::workUnitMinutes(SessionType::Interval, PlanPhase::Peak, 0)
                : null,
        );
    }

    public static function inWindow(Carbon $weekStart, Carbon $raceDate, float $distanceM): bool
    {
        $raceWeekStart = $raceDate->copy()->startOfWeek(Carbon::MONDAY);
        $weeksOut = (int) $weekStart->copy()->startOfWeek(Carbon::MONDAY)->diffInWeeks($raceWeekStart) + 1;

        return $weeksOut >= 1 && $weeksOut <= self::windowWeeks($distanceM);
    }

    public static function windowWeeks(float $distanceM): int
    {
        return $distanceM <= self::SHORT_RACE_MAX_M ? self::SHORT_RACE_WINDOW_WEEKS : self::LONG_RACE_WINDOW_WEEKS;
    }

    public static function kindFor(float $distanceM): string
    {
        return match (true) {
            $distanceM <= self::FIVE_K_MAX_M => self::KIND_5K,
            $distanceM <= self::SHORT_RACE_MAX_M => self::KIND_10K,
            RaceSupport::isMarathonClass($distanceM) => self::KIND_MARATHON,
            default => self::KIND_HALF,
        };
    }

    public function isMarathon(): bool
    {
        return $this->kind === self::KIND_MARATHON;
    }

    public function racesLongAtGoalPace(): bool
    {
        return $this->isMarathon() && in_array($this->band, [RaceAmbitionState::OnTrack, RaceAmbitionState::Unsupported], true);
    }

    public function paceBand(): PaceBand
    {
        return match ($this->kind) {
            self::KIND_5K => PaceBand::Interval,
            self::KIND_MARATHON => PaceBand::Marathon,
            default => PaceBand::Threshold,
        };
    }

    /** @return array{distance_m: int, goal_pace_sec_per_km: int, kind: string, band: string, final_pace_sec_per_km?: int, rep_minutes?: int} */
    public function context(): array
    {
        return array_filter([
            'distance_m' => $this->distanceM,
            'goal_pace_sec_per_km' => $this->goalPaceSecPerKm,
            'kind' => $this->kind,
            'band' => $this->band->value,
            'final_pace_sec_per_km' => $this->finalPaceSecPerKm,
            'rep_minutes' => $this->repMinutes,
        ], static fn (int|string|null $value): bool => $value !== null);
    }

    /**
     * The week's one session that becomes goal-pace work: the first of the
     * kind's own form, otherwise the first Tempo or Interval.
     *
     * @param  array<string, array{session_type: SessionType, ...}>  $rows
     */
    public function replacedDate(array $rows): ?string
    {
        $quality = array_filter($rows, static fn (array $row): bool => in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true));
        ksort($quality);
        $form = self::formFor($this->kind);

        return array_find_key($quality, static fn (array $row): bool => $row['session_type'] === $form)
            ?? array_key_first($quality);
    }

    /** @param  array<string, int|float|string>|null  $context */
    public static function isGoalPace(?array $context): bool
    {
        return isset($context['band']);
    }

    /** @param  array<string, int|float|string>|null  $context */
    public static function isSteppingStone(?array $context): bool
    {
        return ($context['band'] ?? null) === RaceAmbitionState::Unsupported->value || self::finalPaceOf($context) !== null;
    }

    /** The goal-pace close of a block or rep that otherwise runs at the stepping-stone pace, in whole minutes. */
    public static function closingMinutes(float $minutes): float
    {
        return max(1.0, round($minutes * self::CLOSING_SHARE));
    }

    /**
     * The rep length a session keeps from Peak instead of its own phase's.
     *
     * @param  array<string, int|float|string>|null  $context
     */
    public static function repMinutesOf(?array $context): ?int
    {
        return isset($context['rep_minutes']) ? (int) $context['rep_minutes'] : null;
    }

    /**
     * The pace of the session's last work unit when it differs from the rest.
     *
     * @param  array<string, int|float|string>|null  $context
     */
    public static function finalPaceOf(?array $context): ?int
    {
        return isset($context['final_pace_sec_per_km']) ? (int) $context['final_pace_sec_per_km'] : null;
    }

    /**
     * The structure a session is written in: reps for a 5K or 10K goal pace,
     * one continuous block for the half and the marathon, otherwise its own type.
     *
     * @param  array<string, int|float|string>|null  $context
     */
    public static function shapeOf(SessionType $type, ?array $context): SessionType
    {
        if ($type === SessionType::Long || ! self::isGoalPace($context)) {
            return $type;
        }

        return self::formFor($context['kind'] ?? null);
    }

    private static function formFor(int|float|string|null $kind): SessionType
    {
        return in_array($kind, [self::KIND_5K, self::KIND_10K], true) ? SessionType::Interval : SessionType::Tempo;
    }
}

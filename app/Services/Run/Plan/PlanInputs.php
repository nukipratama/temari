<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\AdaptationReason;
use App\Enums\FallOffTilt;
use App\Enums\IntentVerdict;
use App\Enums\PaceBand;
use App\Enums\RaceAmbitionState;
use App\Enums\SessionType;
use Illuminate\Support\Carbon;

/**
 * Everything {@see Periodizer::rowsFor()} needs to compute a plan, read once
 * by {@see PlanInputsGatherer} so the computation itself never touches the
 * database. Assembling one by hand is how the arc's ramp, deload, taper and
 * peak behaviour is asserted without seeding an athlete.
 */
final readonly class PlanInputs
{
    /**
     * @param  list<int>|null  $runDays  Monday-based offsets the athlete chose, if any
     * @param  array{reason: AdaptationReason, deload: bool, quality_delta: int, adherence_pct: int, stimulus_adherence_pct: int}  $adaptation
     * @param  array<string, true>  $pinnedDates  Y-m-d the athlete fixed, never overwritten
     * @param  array<string, true>  $settledDates  Y-m-d already carrying a verdict
     * @param  float|null  $volumeFloorKm  the race season's weekly volume floor, which an adapter deload is allowed to break
     * @param  bool  $increasesHeld  the race block holds flat at its floor until the load guard's recent runs are scored
     * @param  float|null  $resumeTrailingMeanKm  the mean actual weekly km of the four weeks before any taper already run, set only while a race revision is being planned around
     * @param  int  $taperWeeksRun  how many weeks straight before the current one the plan tapered
     * @param  Carbon|null  $raceRevisedAt  when the active race was last moved or revised
     * @param array{easy: int, marathon: int, threshold: int, interval: int}|null $paces
     * @param array<string, array{verdict: IntentVerdict, hard_minutes: int}> $recentPrescriptions
     * @param array<string, array{session_type: SessionType, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, hard_minutes?: float|null, duration_minutes?: float, demanding?: bool}> $fixedSessions
     * @param list<array{date: string, duration_minutes: int|null, hard_minutes: float|null, demanding: bool}> $actualSessions
     * @param  int|null  $timeTrialAimSec  the season’s trial aim: the quality VDOT read at a 5K, the supported time at a 10K
     * @param  list<array{date: string, retry: bool, skipped: bool, baseline?: bool, distance_m?: int}>  $timeTrials  the trials already run, excused or fixed
     * @param  list<string>  $timeTrialEvidenceDates  Y-m-d of confirmed evidence or hard efforts at the trial distance
     * @param  array<int, array{aim_sec: int|null, evidence_dates: list<string>}>  $timeTrialReadings  the aim and recent evidence at each trial distance, by metres
     * @param  int|null  $lastBuildQualityHardMinutes  the hard minutes of the latest Build-phase quality session already behind the athlete
     * @param  int|null  $lastPeakGoalPaceHardMinutes  the hard minutes of the latest Peak-phase goal-pace session already behind the athlete
     * @param  int|null  $raceSupportedTimeSec  the time the athlete's fitness supports at the race distance
     * @param  float  $longestRunSoFarKm  the longer of the longest run of the last 30 days and the longest long run the season has prescribed so far
     * @param  string|null  $lastFastFinishDate  Y-m-d of the latest fast-finish long run already behind the athlete
     * @param  int|null  $supportedTenKTimeSec  the time the athlete's fitness supports over 10K
     * @param  bool  $qualityRestored  the athlete brought back the quality session this week's adaptation dropped
     * @param  bool  $restoredDayOpen  the overridden day is today or later and has no run yet
     * @param  array{date: string, session_type: string, time_trial: bool, baseline?: bool}|null  $droppedQuality  the session this week's adaptation first dropped, kept once recorded
     * @param  bool  $bringBackRefunded  the plan reads the same without the day the athlete brought back over its hard-minute budget or hard-day count
     * @param  bool  $nextWeekQualityDropped  plan next week as a ran-too-hard week would, to find the session it would lose
     */
    public function __construct(
        public int $userId,
        public Carbon $today,
        public Carbon $seasonStart,
        public Carbon $seasonEnd,
        public ?PostRaceRecovery $recovery,
        public ?Carbon $raceDate,
        public ?float $raceDistanceM,
        public int $sessionsPerWeek,
        public ?array $runDays,
        public ?int $longRunDay,
        public array $adaptation,
        public array $pinnedDates,
        public array $settledDates,
        public ?float $projectedRaceSeconds,
        public ?float $volumeFloorKm = null,
        public bool $increasesHeld = false,
        public ?int $raceGoalTimeSec = null,
        public ?array $paces = null,
        public float $longRunBaselineKm = 0.0,
        public float|LongRunCap $longRunCapKm = INF,
        public float $longRunProgressionCapKm = INF,
        public ?float $easyFloorKm = null,
        public array $recentPrescriptions = [],
        public array $fixedSessions = [],
        public array $actualSessions = [],
        public bool $twoRunQualityEligible = false,
        public ?float $resumeTrailingMeanKm = null,
        public ?FallOffTilt $fallOffTilt = null,
        public ?RaceAmbitionState $raceAmbitionState = null,
        public ?float $raceAmbitionGapPct = null,
        public ?int $raceSteppingStonePaceSecPerKm = null,
        public ?int $timeTrialAimSec = null,
        public array $timeTrials = [],
        public array $timeTrialEvidenceDates = [],
        public array $timeTrialReadings = [],
        public ?int $lastBuildQualityHardMinutes = null,
        public ?int $lastPeakGoalPaceHardMinutes = null,
        public ?int $raceSupportedTimeSec = null,
        public float $longestRunSoFarKm = 0.0,
        public ?string $lastFastFinishDate = null,
        public ?int $supportedTenKTimeSec = null,
        public bool $qualityRestored = false,
        public bool $restoredDayOpen = false,
        public ?int $lockedHardCapMinutes = null,
        public ?string $budgetOverrideDate = null,
        public ?string $hardDayOverrideDate = null,
        public bool $bringBackRefunded = false,
        public ?array $droppedQuality = null,
        public bool $nextWeekQualityDropped = false,
        public int $taperWeeksRun = 0,
        public ?Carbon $raceRevisedAt = null,
    ) {
    }

    /**
     * The inputs of a later week: these with the fields that move by then replaced, and nothing the
     * athlete did to this week's plan carried over.
     *
     * @param  array<string, mixed>  $moved
     */
    public function at(array $moved): self
    {
        return clone($this, [
            'qualityRestored' => false,
            'restoredDayOpen' => false,
            'lockedHardCapMinutes' => null,
            'budgetOverrideDate' => null,
            'hardDayOverrideDate' => null,
            'droppedQuality' => null,
            ...$moved,
        ]);
    }

    /**
     * The inputs of the same day once the race has moved, with what the move changes replaced.
     *
     * @param  array<string, mixed>  $changed
     */
    public function withMovedRace(array $changed): self
    {
        return clone($this, $changed);
    }

    public function bringBackDate(): ?string
    {
        return $this->budgetOverrideDate ?? $this->hardDayOverrideDate;
    }

    public function currentWeekQualityDelta(): int
    {
        return $this->qualityRestored && ! $this->restoreLapsed() ? max(0, $this->adaptation['quality_delta']) : $this->adaptation['quality_delta'];
    }

    public function runsPerWeek(): int
    {
        return $this->runDays === null ? $this->sessionsPerWeek : count($this->runDays);
    }

    public function timeTrialDistanceM(): int
    {
        return TimeTrial::distanceFor($this->timeTrialAimSec === null || ! $this->hasQualitySlot() ? null : $this->raceDistanceM, $this->longRunProgressionCapKm);
    }

    public function hasQualitySlot(): bool
    {
        return self::holdsQualitySlot($this->runsPerWeek(), $this->twoRunQualityEligible);
    }

    public static function holdsQualitySlot(int $runsPerWeek, bool $twoRunQualityEligible): bool
    {
        return $runsPerWeek >= WeekPlanBuilder::MIN_SESSIONS_FOR_QUALITY || ($runsPerWeek === 2 && $twoRunQualityEligible);
    }

    public function qualityDeltaFor(Carbon $weekStart): int
    {
        return match (true) {
            $weekStart->isSameDay($this->currentWeekStart()) => $this->currentWeekQualityDelta(),
            $this->nextWeekQualityDropped && $weekStart->isSameDay($this->currentWeekStart()->addWeek()) => -1,
            default => 0,
        };
    }

    public function withNextWeekQualityDropped(): self
    {
        return clone($this, ['nextWeekQualityDropped' => true]);
    }

    public function refundsOverride(): bool
    {
        return ($this->restoreLapsed() && $this->restoredDayOpen) || $this->bringBackRefunded;
    }

    private function restoreLapsed(): bool
    {
        return $this->qualityRestored && $this->adaptation['reason'] !== AdaptationReason::RanTooHard;
    }

    public function withQualityRestored(bool $restored): self
    {
        return clone($this, ['qualityRestored' => $restored]);
    }

    public function withBringBackRefunded(): self
    {
        return clone($this, ['budgetOverrideDate' => null, 'hardDayOverrideDate' => null, 'bringBackRefunded' => true]);
    }

    public function currentWeekStart(): Carbon
    {
        return $this->today->copy()->startOfWeek(Carbon::MONDAY);
    }

    /** The last date the horizon materializes, and the far edge of the stale-row sweep. */
    public function horizonEnd(): Carbon
    {
        return $this->currentWeekStart()->addWeeks(Periodizer::HORIZON_WEEKS - 1)->addDays(6);
    }

    /**
     * The arc is counted from the season's own start, not from today — see
     * `docs/decisions/the-arc-is-anchored-once.md`.
     */
    public function arcStart(): Carbon
    {
        return $this->seasonStart->copy()->startOfWeek(Carbon::MONDAY);
    }

    public function isSelfScaled(): bool
    {
        return !$this->raceDate instanceof Carbon;
    }
}

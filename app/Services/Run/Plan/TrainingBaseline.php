<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\FallOffTilt;
use App\Enums\PlanPhase;
use App\Enums\RaceSupport;
use App\Enums\SessionType;
use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolveRecentEasyPaceAction;
use App\Actions\Run\Plan\ResolveRecentLongestRunAction;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Actions\Run\Plan\ResolveTrainingPreferenceAction;
use App\Actions\Run\Plan\ResolveSeasonAction;

/**
 * The athlete's own recent behavior, read fresh every time it's asked for (see
 * `docs/features/plan-periodizer.md`).
 *
 * Prescribes a frequency and volume the athlete already has: session count from the trailing 6-week
 * average run count (clamped 3-6), weekly volume from a trimmed mean of those weeks, and the long
 * run derived as a share of that volume rather than read off the single longest recent run. See
 * docs/decisions/plan-volume-anchors-on-weekly-mean.md.
 *
 * That trailing mean sets the volume at the start of a {@see Season}; the row's anchor then moves
 * only by {@see SeasonService} (a collapse, a return from a break, or growth after three steady
 * weeks), and every caller reads the anchor of the season covering `$asOf`. See
 * docs/decisions/the-arc-is-anchored-once.md and docs/decisions/the-anchor-grows-after-three-steady-weeks.md.
 *
 * An explicit {@see TrainingPreference} sits above both: a set `sessions_per_week` always wins over
 * the behavioral average (the caller already validated it against `WeekPlanBuilder`'s supported
 * range). With no logged weeks *and* no preference, `experience_level` picks the cold-start default
 * to seed.
 *
 * @phpstan-type LaidOutBlock array{shapes: array<string, array{SessionType, int, float, FallOffTilt|null, PlanPhase|null}>, sessions: list<string>, km_per_baseline_km: float, race_km: float}
 * @phpstan-type AsOfReading array{sessions_per_week: int, weekly_volume_km: float, long_run_progression_cap_km: float, long_run_ceiling_km: float, layout: WeekLayout, easy_floor_km: float|null}
 * @phpstan-type WeekLayout array{projected_race_seconds: float|null, fall_off_tilt: FallOffTilt|null, run_days: list<int>|null, long_run_day: int|null, two_run_quality_eligible: bool}
 */
final class TrainingBaseline
{
    private const int TRAILING_WEEKS = 6;

    /** Below this many logged weeks there is nothing to trim, so the plain mean stands. */
    private const int MIN_WEEKS_TO_TRIM = 3;

    private const int MIN_SESSIONS_PER_WEEK = 3;

    private const int MAX_SESSIONS_PER_WEEK = 6;

    /** Floor for a brand-new athlete with no logged weeks and no stated experience level. */
    private const float DEFAULT_WEEKLY_VOLUME_KM = 15.0;

    /**
     * Cold-start `[sessions_per_week, weekly_volume_km]` seed by self-reported
     * experience, used only when the athlete has zero logged weeks.
     *
     * @var array<string, array{0: int, 1: float}>
     */
    private const array EXPERIENCE_SEED = [
        'new_to_running' => [3, 8.0],
        'returning' => [4, 14.0],
        'experienced' => [5, 22.0],
    ];

    /**
     * Long-run share of weekly volume, as `[volume_below_km, share]` ascending, with the flat
     * high-volume share past the last band; the share rises as volume falls, since Daniels' 25%
     * and Pfitzinger's 25-30% assume more mileage than a beginner runs.
     *
     * @var list<array{0: float, 1: float}>
     */
    private const array LONG_RUN_SHARE_BANDS = [
        [30.0, 0.35],
        [60.0, 0.30],
    ];

    private const float LONG_RUN_SHARE_ABOVE_BANDS = 0.25;

    /**
     * Long-run ceiling in km, as `[race_distance_below_m, cap_km]` ascending, with the marathon cap
     * past the last band; a table because the long-run to race-distance ratio inverts with distance.
     *
     * @var list<array{0: float, 1: float}>
     */
    private const array LONG_RUN_CAP_BANDS = [
        [6000.0, 16.0],
        [12000.0, 20.0],
    ];

    private const float LONG_RUN_CAP_UP_TO_MARATHON_CLASS_KM = 22.0;

    private const float LONG_RUN_CAP_MARATHON_KM = 35.0;

    /**
     * With no race goal there is no distance to band against; the half-marathon cap stands in and
     * keeps a runaway volume figure bounded.
     */
    private const float LONG_RUN_CAP_NO_RACE_KM = 22.0;

    /**
     * The ceiling on a long run is time on feet, not distance (Daniels caps at 2.5 hours). Skipped
     * when the athlete has no VDOT yet.
     */
    private const int LONG_RUN_CAP_MINUTES = 150;

    private const float MIN_LONG_RUN_KM = 3.0;

    public const int RECENT_RUN_WINDOW_DAYS = 30;

    public const float MAX_RECENT_LONG_RUN_INCREASE = 1.1;

    public const int EASY_FLOOR_MINUTES = 30;

    private const int RECENT_EASY_PACE_WINDOW_DAYS = 28;

    /**
     * Below the marathon threshold the long run should reach the race distance itself at some point
     * in the arc; the volume share alone never gets a low-mileage athlete there. A marathon is exempt,
     * see {@see self::LONG_RUN_CAP_BANDS}.
     */
    private const float RACE_DISTANCE_FLOOR_THRESHOLD_M = RaceSupport::MARATHON_CLASS_ABOVE_M;

    /** The share of the week a race block's other days let the long run they are sized from reach. */
    private const float OTHER_DAYS_HALF_WEEK = 0.5;

    /**
     * The long run a race distance wants the athlete to reach by the block's
     * peak, as `[distance_up_to_m, km]` ascending, with the marathon target
     * past the last band. Bounded by the athlete's own `long_run_cap_km`.
     *
     * @var list<array{0: float, 1: float}>
     */
    private const array READINESS_LONG_RUN_BANDS = [
        [15_000.0, 12.0],
        [25_000.0, 18.0],
    ];

    private const float READINESS_LONG_RUN_MARATHON_KM = 30.0;

    /** Sized against this baseline so {@see SegmentGenerator::coreKmFor()}'s 0.1 km rounding stays negligible. */
    private const float REFERENCE_BASELINE_KM = 100.0;

    /** How far back the volume floor averages the athlete's actual weeks. */
    private const int VOLUME_FLOOR_WEEKS = 12;

    /** How far back the established level looks for the athlete's best six weeks. */
    public const int ESTABLISHED_LEVEL_WEEKS = 26;

    /** The share of a level a week has to reach to count as run at it. */
    public const float AT_LEVEL_SHARE = 0.75;

    /** How many of a window's weeks have to be run at its level for the athlete to have held it. */
    private const int LEVEL_HELD_WEEKS = 3;

    public function __construct(
        private readonly VdotEstimator $vdotEstimator,
        private readonly TrainingPaceCalculator $paceCalculator,
        private readonly ResolveActiveRaceAction $activeRace,
        private readonly ResolveTrainingPreferenceAction $trainingPreference,
        private readonly ResolveTrailingWeeksAction $weeklySnapshots,
        private readonly ResolveRecentLongestRunAction $recentLongestRun,
        private readonly ResolveRecentEasyPaceAction $recentEasyPace,
        private readonly ResolveSeasonAction $season,
        private readonly RaceAmbitionAssessor $ambition,
        private readonly ?PlanProjection $projection = null,
    ) {
    }

    /** The same rules reading the weeks and runs a projection holds, with fitness as it stands today. */
    public function reading(PlanProjection $projection): self
    {
        return new self($this->vdotEstimator, $this->paceCalculator, $projection->activeRace, $this->trainingPreference, $projection->weeks, $projection->longestRun, $this->recentEasyPace, $this->season, $this->ambition, $projection);
    }

    /** The same rules under another reading of the active race. */
    public function withRace(ResolveActiveRaceAction $activeRace): self
    {
        return new self($this->vdotEstimator, $this->paceCalculator, $activeRace, $this->trainingPreference, $this->weeklySnapshots, $this->recentLongestRun, $this->recentEasyPace, $this->season, $this->ambition, $this->projection);
    }

    private function fitnessDate(Carbon $asOf): Carbon
    {
        return $this->projection instanceof PlanProjection ? $this->projection->knownOn : $asOf;
    }

    /**
     * The race block's weeks, keyed on every input {@see self::buildBlock()}
     * reads. Bound `scoped()` in AppServiceProvider so the memo survives
     * across the season summary, compliance scoring and plan render entry
     * points within one request.
     *
     * @var array<string, list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>>
     */
    private array $blockMemo = [];

    /**
     * The block's volume floor, keyed on the block key plus the season's
     * `volume_floor_km`, `sessionsPerWeek`, the two session ceilings and the
     * week layout — the only other inputs {@see self::computeVolumeFloorKm()} reads.
     *
     * @var array<string, float>
     */
    private array $volumeFloorMemo = [];

    /**
     * A block's sessions before any baseline sizes them, keyed on what {@see WeekPlanBuilder::build()} reads.
     *
     * @var array<string, LaidOutBlock>
     */
    private array $laidOutMemo = [];

    /** @var array<string, AsOfReading> keyed by Y-m-d */
    private array $asOfMemo = [];

    /** @var array<string, array<int, float>> what a laid-out block adds up to with no ceiling, by its baseline in tenths of a km */
    private array $uncappedBlockKm = [];

    /** @var array<string, int> the baseline last solved for a laid-out block, in tenths of a km: where its next solve starts looking */
    private array $solvedTenths = [];

    /**
     * @return array{sessions_per_week: int, weekly_volume_km: float, long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, self_scaled: bool, easy_floor_km: float|null}
     */
    public function forUser(User $user, Carbon $asOf): array
    {
        return $this->forSeason($user, $asOf, $this->seasonFor($user, $asOf));
    }

    /**
     * {@see self::forUser()} for a given season row, saved or not, so a level can be sized before it
     * is stored. `$staged` false lifts the 110% cap, for the long run the season settles at.
     *
     * @return array{sessions_per_week: int, weekly_volume_km: float, long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, self_scaled: bool, easy_floor_km: float|null}
     */
    public function forSeason(User $user, Carbon $asOf, ?Season $season, bool $staged = true): array
    {
        $read = $this->readAsOf($user, $asOf);
        $sessionsPerWeek = $read['sessions_per_week'];
        $weeklyVolumeKm = $season->anchor_weekly_volume_km ?? $read['weekly_volume_km'];

        $race = ($this->activeRace)($user->id);
        $longRunProgressionCapKm = $staged ? $read['long_run_progression_cap_km'] : INF;
        $ceilingKm = $read['long_run_ceiling_km'];
        $blockKey = null;
        $raceBlock = null;
        if ($race instanceof RaceGoal && $season instanceof Season) {
            $blockKey = self::blockKey($race, $season);
            $raceBlock = $this->blockMemo[$blockKey] ??= $this->buildBlock($race, $season);
        }
        $halfWeekKm = $race instanceof RaceGoal
            ? max(self::MIN_LONG_RUN_KM, min($ceilingKm, max($weeklyVolumeKm, (float) $season?->volume_floor_km) * self::OTHER_DAYS_HALF_WEEK))
            : $ceilingKm;
        $longRunKm = $this->longRunKm($race, $weeklyVolumeKm, $season, $halfWeekKm, $longRunProgressionCapKm, $sessionsPerWeek, $asOf, $read['layout'], $raceBlock, (string) $blockKey);
        $longRunCap = new LongRunCap($ceilingKm);
        if ($race instanceof RaceGoal) {
            $block = $raceBlock === null || $season->increases_held ? [] : $raceBlock;
            $targetKm = $block === [] ? 0.0 : self::longRunTargetKm($race, $ceilingKm);
            $longRunCap = new LongRunCap(min($ceilingKm, max($halfWeekKm, $targetKm)), $longRunKm, $halfWeekKm);
            $longRunKm = max($longRunKm, round(min(self::longRunTargetFloorKm($race, $block, $ceilingKm), $longRunCap->longKm), 1));
        }

        return [
            'sessions_per_week' => $sessionsPerWeek,
            'weekly_volume_km' => $weeklyVolumeKm,
            'long_run_km' => $longRunKm,
            'long_run_cap_km' => $longRunCap,
            'long_run_progression_cap_km' => $longRunProgressionCapKm,
            'self_scaled' => !$race instanceof RaceGoal,
            'easy_floor_km' => $read['easy_floor_km'],
        ];
    }

    /**
     * Everything {@see self::forSeason()} reads that no season's level changes. A projection has settled
     * every week and run before a day by the time it asks about that day, so it reads each day once.
     *
     * @return AsOfReading
     */
    private function readAsOf(User $user, Carbon $asOf): array
    {
        if (! $this->projection instanceof PlanProjection) {
            return $this->computeAsOf($user, $asOf);
        }

        return $this->asOfMemo[$asOf->toDateString()] ??= $this->computeAsOf($user, $asOf);
    }

    /** @return AsOfReading */
    private function computeAsOf(User $user, Carbon $asOf): array
    {
        $preference = ($this->trainingPreference)($user->id);
        $weeks = $this->trailingWeeks($user, $asOf);
        $seed = self::seedFor($preference, $weeks);

        return [
            'sessions_per_week' => $preference->sessions_per_week ?? ($weeks->isEmpty() ? $seed[0] ?? self::MIN_SESSIONS_PER_WEEK : self::clampSessions((float) $weeks->avg('runs'))),
            'weekly_volume_km' => $this->weeklyVolumeKm($weeks, $seed),
            'long_run_progression_cap_km' => $this->recentLongRunCapKm($user, $asOf, $seed),
            'long_run_ceiling_km' => $this->longRunCapKm(($this->activeRace)($user->id), $user, $asOf),
            'layout' => $this->weekLayout($user, $asOf),
            'easy_floor_km' => $this->easyFloorKm($user, $asOf),
        ];
    }

    /**
     * Thirty minutes at the athlete's easy pace: the VDOT easy band, otherwise
     * their recent median moving pace. Null with neither. Unrounded, so
     * {@see SegmentGenerator} can read that pace back from it.
     */
    private function easyFloorKm(User $user, Carbon $asOf): ?float
    {
        $paces = $this->paceCalculator->fromVdotResult($this->vdotEstimator->estimate($user, $this->fitnessDate($asOf)));
        $easySecPerKm = $paces['easy'] ?? ($this->recentEasyPace)($user->id, $this->fitnessDate($asOf), self::RECENT_EASY_PACE_WINDOW_DAYS);

        return $easySecPerKm === null || $easySecPerKm <= 0 ? null : self::EASY_FLOOR_MINUTES * 60 / $easySecPerKm;
    }

    /**
     * The inputs, beyond phase and session count, that {@see Periodizer} lays
     * a week out with through {@see WeekPlanBuilder::build()}, read as of
     * `$asOf` the way {@see PlanInputsGatherer} reads them for a regeneration.
     *
     * @return WeekLayout
     */
    public function weekLayout(User $user, Carbon $asOf): array
    {
        $race = ($this->activeRace)($user->id);
        $preference = ($this->trainingPreference)($user->id);
        $estimate = $this->vdotEstimator->estimate($user, $this->fitnessDate($asOf));
        $weekStart = $asOf->copy()->startOfWeek(Carbon::MONDAY);
        $from = $weekStart->copy()->subWeeks(self::TRAILING_WEEKS)->toDateString();
        $before = $weekStart->toDateString();
        $weeks = ($this->weeklySnapshots)($user->id, $asOf->toDateString(), self::TRAILING_WEEKS + 1)
            ->filter(static fn (WeeklySnapshot $week): bool => $week->weekEndingDay() < $before && $week->weekEndingDay() >= $from);

        return [
            'projected_race_seconds' => $race instanceof RaceGoal ? (float) $this->ambition->assess($user, $race, $this->fitnessDate($asOf))->prescribedTimeSec() : null,
            'fall_off_tilt' => FallOffTilt::fromFallOff($estimate['k'] ?? null, $estimate['k_fitted'] ?? false),
            'run_days' => $preference?->run_days,
            'long_run_day' => $preference?->long_run_day,
            'two_run_quality_eligible' => $this->paceCalculator->fromVdotResult($estimate) !== null && $weeks->count() >= self::TRAILING_WEEKS
                && $weeks->every(static fn (WeeklySnapshot $week): bool => $week->runs >= 2),
        ];
    }

    /**
     * The live trailing read, ignoring whatever the season has frozen — the
     * value {@see SeasonService} anchors a new arc to, and the one it
     * re-anchors against when the athlete's own volume has collapsed away
     * from it.
     */
    public function trailingWeeklyVolumeKm(User $user, Carbon $asOf): float
    {
        $preference = ($this->trainingPreference)($user->id);
        $weeks = $this->trailingWeeks($user, $asOf);

        return $this->weeklyVolumeKm($weeks, self::seedFor($preference, $weeks));
    }

    /**
     * The plain mean of the athlete's last twelve logged weeks — what they
     * actually run, and the level a race block may not prescribe below.
     * Null with no logged weeks at all.
     */
    public function recentWeeklyMeanKm(User $user, Carbon $asOf): ?float
    {
        $weeks = ($this->weeklySnapshots)($user->id, $asOf->toDateString(), self::VOLUME_FLOOR_WEEKS);

        return $weeks->isEmpty() ? null : round((float) $weeks->avg(fn (WeeklySnapshot $week): float => (float) $week->distance_km), 2);
    }

    /**
     * The highest six-week trimmed mean among the athlete's last 26 logged
     * weeks that three of its weeks were run at: the level a return from a
     * break climbs back to. Null with fewer than six weeks or no held window with volume.
     */
    public function establishedLevelKm(User $user, Carbon $asOf): ?float
    {
        $volumes = $this->establishedLevelWeeks($user, $asOf)->map(static fn (WeeklySnapshot $week): float => (float) $week->distance_km)->values();

        $levelKm = 0.0;
        for ($start = 0; $start + self::TRAILING_WEEKS <= $volumes->count(); $start++) {
            $window = $volumes->slice($start, self::TRAILING_WEEKS);
            $windowKm = self::trimmedMean($window);
            if ($window->filter(static fn (float $km): bool => $km >= $windowKm * self::AT_LEVEL_SHARE)->count() >= self::LEVEL_HELD_WEEKS) {
                $levelKm = max($levelKm, $windowKm);
            }
        }

        return $levelKm > 0.0 ? round($levelKm, 2) : null;
    }

    /**
     * Whole weeks since the athlete's last logged week of at least `$km` whose
     * trailing six-week mean also reached `$km`, so one strong week after a low
     * stretch does not end it, else the last week whose trailing mean reached it;
     * counted back from `$asOf`'s week, and the whole lookback when there is none.
     */
    public function weeksSinceKm(User $user, Carbon $asOf, float $km): int
    {
        $weeks = $this->establishedLevelWeeks($user, $asOf)->values();
        $volumes = $weeks->map(static fn (WeeklySnapshot $week): float => (float) $week->distance_km);

        $reachedByMean = static fn (int $i): bool => self::windowMean($volumes->slice($i, self::TRAILING_WEEKS)) >= $km;

        $week = $weeks->first(static fn (WeeklySnapshot $week, int $i): bool => $volumes[$i] >= $km && $reachedByMean($i))
            ?? $weeks->first(static fn (WeeklySnapshot $week, int $i): bool => $reachedByMean($i));

        return $week === null
            ? self::ESTABLISHED_LEVEL_WEEKS
            : (int) $week->week_ending->copy()->startOfDay()->diffInWeeks($asOf->copy()->startOfWeek(Carbon::MONDAY));
    }

    /** @param  Collection<int, float>  $volumes */
    private static function windowMean(Collection $volumes): float
    {
        return $volumes->count() < self::MIN_WEEKS_TO_TRIM ? (float) $volumes->avg() : self::trimmedMean($volumes);
    }

    /** @return Collection<int, WeeklySnapshot> */
    private function establishedLevelWeeks(User $user, Carbon $asOf): Collection
    {
        return ($this->weeklySnapshots)($user->id, $asOf->toDateString(), self::ESTABLISHED_LEVEL_WEEKS);
    }

    /**
     * The arc covering `$asOf`. The latest season *starting* on or before the
     * date wins, so a day is always measured against the arc it was actually
     * prescribed under, which is what keeps a late compliance verdict honest.
     */
    private function seasonFor(User $user, Carbon $asOf): ?Season
    {
        return $this->season->currentAsOf($user->id, $asOf);
    }

    /**
     * @param  Collection<int, WeeklySnapshot>  $weeks
     * @return array{int, float}|null
     */
    private static function seedFor(?TrainingPreference $preference, Collection $weeks): ?array
    {
        $experienceLevel = $preference?->experience_level;

        return ($weeks->isEmpty() && $experienceLevel !== null) ? self::EXPERIENCE_SEED[$experienceLevel->value] : null;
    }

    /** @return Collection<int, WeeklySnapshot> */
    private function trailingWeeks(User $user, Carbon $asOf): Collection
    {
        return ($this->weeklySnapshots)($user->id, $asOf->toDateString(), self::TRAILING_WEEKS);
    }

    private static function clampSessions(float $avgRuns): int
    {
        return max(self::MIN_SESSIONS_PER_WEEK, min(self::MAX_SESSIONS_PER_WEEK, (int) round($avgRuns)));
    }

    /**
     * A trimmed mean — drop the highest and lowest week, average the rest —
     * so one 44 km week and one injured week neither of them typical cannot
     * move the anchor. Still tracks a genuine ramp, where a median would lag.
     *
     * @param  Collection<int, WeeklySnapshot>  $weeks
     * @param  array{0: int, 1: float}|null  $seed
     */
    private function weeklyVolumeKm(Collection $weeks, ?array $seed): float
    {
        $volumes = $weeks->map(fn (WeeklySnapshot $week): float => (float) $week->distance_km)->values();

        $mean = match (true) {
            $volumes->isEmpty() => 0.0,
            $volumes->count() < self::MIN_WEEKS_TO_TRIM => (float) $volumes->avg(),
            default => self::trimmedMean($volumes),
        };

        return $mean > 0.0 ? $mean : ($seed[1] ?? self::DEFAULT_WEEKLY_VOLUME_KM);
    }

    /** @param  Collection<int, float>  $volumes */
    private static function trimmedMean(Collection $volumes): float
    {
        $sorted = $volumes->sort()->values();

        return (float) $sorted->slice(1, $sorted->count() - 2)->avg();
    }

    /**
     * Volume decides the long run, not the other way round, and a race block
     * raises it only as far as its three floors ask. A block whose increases
     * are held takes the volume floor alone, over its flat curve.
     *
     * @param  WeekLayout  $layout
     * @param  list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>|null  $block  the race block's own weeks with the multiplier each earns, counted from the season's start
     */
    private function longRunKm(?RaceGoal $race, float $weeklyVolumeKm, ?Season $season, float $capKm, float $progressionCapKm, int $sessionsPerWeek, Carbon $asOf, array $layout, ?array $block, string $blockKey): float
    {
        $selfScaledAnchorKm = $race instanceof RaceGoal ? null : $season?->anchor_weekly_volume_km;

        $derived = max(
            $selfScaledAnchorKm === null
                ? $weeklyVolumeKm * self::longRunShare($weeklyVolumeKm)
                : $this->selfScaledBaselineKm($selfScaledAnchorKm, $sessionsPerWeek, $asOf, $capKm, $progressionCapKm, $layout),
            !$race instanceof RaceGoal || $block === null || !$season instanceof Season || $season->increases_held ? 0.0 : self::longRunTargetFloorKm($race, $block, $capKm),
            !$race instanceof RaceGoal || $block === null || !$season instanceof Season ? 0.0 : $this->volumeFloorKm($race, $block, $blockKey, $season, $sessionsPerWeek, $capKm, $progressionCapKm, $layout),
        );

        return max(round(min($derived, $capKm), 1), self::MIN_LONG_RUN_KM);
    }

    /**
     * The ceiling on any single long run: the race-distance band or time on feet, whichever binds
     * first. Returned by {@see self::forUser()} because capping the baseline alone left
     * {@see SegmentGenerator::coreKmFor()}'s volume-multiplied prescription unbounded.
     */
    public function longRunCapKm(?RaceGoal $race, User $user, Carbon $asOf): float
    {
        return max(self::MIN_LONG_RUN_KM, min(self::raceBandCapKm($race), $this->timeCapKm($user, $asOf)));
    }

    /**
     * The ceiling on every single session: 110% of the longest run in the last
     * 30 days, or the cold-start long run when there is none.
     *
     * @param  array{0: int, 1: float}|null  $seed
     */
    private function recentLongRunCapKm(User $user, Carbon $asOf, ?array $seed): float
    {
        $longestDistanceM = ($this->recentLongestRun)($user->id, $asOf, self::RECENT_RUN_WINDOW_DAYS);

        if ($longestDistanceM === null) {
            $coldStartVolumeKm = $seed[1] ?? self::DEFAULT_WEEKLY_VOLUME_KM;

            return max(self::MIN_LONG_RUN_KM, round($coldStartVolumeKm * self::longRunShare($coldStartVolumeKm), 1));
        }

        return self::progressionCapKm($longestDistanceM / 1000);
    }

    public static function progressionCapKm(float $longestKm): float
    {
        return max(self::MIN_LONG_RUN_KM, round($longestKm * self::MAX_RECENT_LONG_RUN_INCREASE, 1));
    }

    private static function blockKey(RaceGoal $race, Season $season): string
    {
        return implode('|', [
            $race->id,
            $race->race_date->toDateString(),
            $race->distance_m,
            $season->id,
            $season->starts_at->toDateString(),
            $season->increases_held ? '1' : '0',
        ]);
    }

    /** @return list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}> */
    private function buildBlock(RaceGoal $race, Season $season): array
    {
        $weeks = PhaseSchedule::forRace($season->starts_at, $race->race_date, (float) $race->distance_m);
        $zones = array_column($weeks, 'zone');
        $multipliers = PhaseSchedule::volumeMultipliers(array_column($weeks, 'phase'), $season->increases_held, $zones);

        $block = [];
        foreach ($weeks as $i => $week) {
            if ($zones[$i] === PhaseSchedule::ZONE_BLOCK) {
                $block[] = ['week_start' => $week['week_start'], 'phase' => $week['phase'], 'multiplier' => $multipliers[$i]];
            }
        }

        return $block;
    }

    /**
     * The baseline the block has to start from for its long run to REACH its target at the block's
     * own peak: the race distance itself below the marathon threshold, and the readiness distance for
     * every race, capped by the athlete's own ceiling, divided by the biggest Build or Peak
     * multiplier. Taper and Deload never count as the ramp's high-water mark; a block holding neither
     * phase gets no floor.
     *
     * @param  list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>  $block
     */
    private static function longRunTargetFloorKm(RaceGoal $race, array $block, float $capKm): float
    {
        $rampMultipliers = [];
        foreach ($block as $week) {
            if (in_array($week['phase'], [PlanPhase::Build, PlanPhase::Peak], true)) {
                $rampMultipliers[] = $week['multiplier'];
            }
        }
        if ($rampMultipliers === []) {
            return 0.0;
        }

        return ceil(self::longRunTargetKm($race, $capKm) / max($rampMultipliers) * 10) / 10;
    }

    /** The long run the race wants by the block's peak: its own distance below the marathon threshold, and the readiness distance for every race. */
    private static function longRunTargetKm(RaceGoal $race, float $capKm): float
    {
        $distanceM = (float) $race->distance_m;

        return max(
            $distanceM <= self::RACE_DISTANCE_FLOOR_THRESHOLD_M ? $distanceM / 1000.0 : 0.0,
            min(self::readinessLongRunKm($distanceM), $capKm),
        );
    }

    /**
     * The baseline at which the block's weeks, as {@see WeekPlanBuilder} lays
     * them out with {@see self::weekLayout()} and {@see SegmentGenerator::coreKmFor()}
     * sizes them under `long_run_cap_km` and `long_run_progression_cap_km`,
     * average the season's volume floor. Deload and Taper weeks sit under the
     * floor; the Build and Peak weeks carry the difference. Where those
     * ceilings hold the block under the floor at every baseline, it is the
     * smallest baseline that reaches the most they allow.
     *
     * A block holding its increases has no ramp to carry that difference, so the floor is solved
     * over its training weeks alone.
     *
     * @param  list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>  $block
     * @param  WeekLayout  $layout
     */
    private function volumeFloorKm(RaceGoal $race, array $block, string $blockKey, Season $season, int $sessionsPerWeek, float $longRunCapKm, float $progressionCapKm, array $layout): float
    {
        $key = implode('|', [$blockKey, $season->volume_floor_km ?? 'null', $sessionsPerWeek, $longRunCapKm, $progressionCapKm, json_encode($layout, JSON_THROW_ON_ERROR)]);

        return $this->volumeFloorMemo[$key] ??= $this->computeVolumeFloorKm($race, $block, $season, $sessionsPerWeek, $longRunCapKm, $progressionCapKm, $layout);
    }

    /**
     * @param  list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>  $block
     * @param  WeekLayout  $layout
     */
    private function computeVolumeFloorKm(RaceGoal $race, array $block, Season $season, int $sessionsPerWeek, float $longRunCapKm, float $progressionCapKm, array $layout): float
    {
        $floorKm = $season->volume_floor_km;
        if ($season->increases_held) {
            $block = array_values(array_filter(
                $block,
                static fn (array $week): bool => ! in_array($week['phase'], [PlanPhase::Deload, PlanPhase::Taper], true),
            ));
        }
        if ($floorKm === null || $block === []) {
            return 0.0;
        }

        return $this->baselineAveragingKm($floorKm, $block, $sessionsPerWeek, $race, $longRunCapKm, $progressionCapKm, $layout);
    }

    /**
     * A self-scaled season's baseline: the one at which its four-week cycle,
     * as {@see WeekPlanBuilder} lays it out and {@see SegmentGenerator::coreKmFor()}
     * sizes it under `long_run_cap_km` and `long_run_progression_cap_km`,
     * averages the frozen anchor, or the most those ceilings allow.
     *
     * @param  WeekLayout  $layout
     */
    private function selfScaledBaselineKm(float $anchorKm, int $sessionsPerWeek, Carbon $asOf, float $longRunCapKm, float $progressionCapKm, array $layout): float
    {
        $phases = [PlanPhase::Build, PlanPhase::Build, PlanPhase::Build, PlanPhase::Deload];
        $multipliers = PhaseSchedule::volumeMultipliers($phases, true);
        $weekStart = $asOf->copy()->startOfWeek(Carbon::MONDAY);
        $cycle = array_map(
            static fn (PlanPhase $phase, float $multiplier): array => ['week_start' => $weekStart, 'phase' => $phase, 'multiplier' => $multiplier],
            $phases,
            $multipliers,
        );

        return $this->baselineAveragingKm($anchorKm, $cycle, $sessionsPerWeek, null, $longRunCapKm, $progressionCapKm, $layout);
    }

    /**
     * The baseline at which $weeks average $targetKm. Uncapped, every session
     * scales linearly off the baseline except race day, so it solves in one
     * step. Where the ceilings cut that figure's weeks, the block is no longer
     * linear in the baseline and the solve bisects for the smallest baseline
     * reaching the target, or the most the ceilings allow when that is less.
     * With no race the build weeks carry what a recovery week's cut takes off the
     * 110% cap; a race block leaves it off, so its other days keep their size.
     *
     * @param  list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>  $weeks
     * @param  WeekLayout  $layout
     */
    private function baselineAveragingKm(float $targetKm, array $weeks, int $sessionsPerWeek, ?RaceGoal $race, float $longRunCapKm, float $progressionCapKm, array $layout): float
    {
        $raceDistanceM = $race instanceof RaceGoal ? (float) $race->distance_m : null;
        [$laidOutKey, $laidOut] = $this->laidOut($weeks, $sessionsPerWeek, $race, $layout);
        ['km_per_baseline_km' => $kmPerBaselineKm, 'race_km' => $raceKm] = $laidOut;

        if ($kmPerBaselineKm <= 0.0) {
            return 0.0;
        }

        $targetBlockKm = $targetKm * count($weeks);
        $linearKm = ceil(max(0.0, $targetBlockKm - $raceKm) / $kmPerBaselineKm * 10) / 10;

        $blockKm = static function (float $baselineKm, float $longRunCapKm, float $progressionCapKm) use ($laidOut, $raceDistanceM): float {
            $kmByShape = array_map(
                static fn (array $session): float => SegmentGenerator::coreKmFor($session[0], $session[1], $baselineKm, $session[2], $longRunCapKm, $raceDistanceM, $progressionCapKm, $session[3], phase: $session[4]),
                $laidOut['shapes'],
            );
            $km = 0.0;
            foreach ($laidOut['sessions'] as $shape) {
                $km += $kmByShape[$shape];
            }

            return $km;
        };
        $linearTenths = (int) round($linearKm * 10);
        $uncappedKm = $this->uncappedBlockKm[$laidOutKey][$linearTenths] ??= $blockKm($linearKm, INF, INF);
        if ($blockKm($linearKm, $longRunCapKm, $progressionCapKm) >= $uncappedKm) {
            return $linearKm;
        }

        $reachableKm = min($targetBlockKm, $blockKm(INF, $longRunCapKm, $progressionCapKm));
        $tenths = self::smallestReaching(
            static fn (int $tenths): bool => $blockKm($tenths / 10, $longRunCapKm, $progressionCapKm) >= $reachableKm,
            $this->solvedTenths[$laidOutKey] ?? $linearTenths,
        );
        $this->solvedTenths[$laidOutKey] = $tenths;

        return $tenths / 10;
    }

    /**
     * The smallest whole number from one up that `$reaches`, for a test that holds from some number on,
     * stepping out from `$near` in doubling strides before it bisects.
     *
     * @param  callable(int): bool  $reaches
     */
    private static function smallestReaching(callable $reaches, int $near): int
    {
        $stride = 1;
        $high = max(1, $near);
        if ($reaches($high)) {
            $low = max(0, $high - $stride);
            while ($low > 0 && $reaches($low)) {
                [$high, $stride] = [$low, $stride * 2];
                $low = max(0, $high - $stride);
            }
        } else {
            do {
                [$low, $high, $stride] = [$high, $high + $stride, $stride * 2];
            } while (! $reaches($high));
        }
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            if ($reaches($middle)) {
                $high = $middle;
            } else {
                $low = $middle;
            }
        }

        return $high;
    }

    /**
     * @param  list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>  $weeks
     * @param  WeekLayout  $layout
     * @return array{string, LaidOutBlock} with the key it is remembered under
     */
    private function laidOut(array $weeks, int $sessionsPerWeek, ?RaceGoal $race, array $layout): array
    {
        $key = json_encode([array_map(static fn (array $week): array => [$week['week_start']->toDateString(), $week['phase'], $week['multiplier']], $weeks), $sessionsPerWeek, $race?->distance_m, $race?->race_date->toDateString(), $layout], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return [$key, $this->laidOutMemo[$key] ??= self::layOut($weeks, $sessionsPerWeek, $race, $layout)];
    }

    /**
     * @param  list<array{week_start: Carbon, phase: PlanPhase, multiplier: float}>  $weeks
     * @param  WeekLayout  $layout
     * @return LaidOutBlock
     */
    private static function layOut(array $weeks, int $sessionsPerWeek, ?RaceGoal $race, array $layout): array
    {
        $raceDistanceM = $race instanceof RaceGoal ? (float) $race->distance_m : null;
        $shapes = [];
        $sessions = [];
        $kmPerBaselineKm = 0.0;
        $raceKm = 0.0;
        foreach ($weeks as $week) {
            $days = WeekPlanBuilder::build($week['week_start'], $week['phase'], $sessionsPerWeek, [], $raceDistanceM, !$race instanceof RaceGoal, preferredOffsets: $layout['run_days'], preferredLongOffset: $layout['long_run_day'], projectedRaceSeconds: $layout['projected_race_seconds'], raceDate: $race?->race_date, twoRunQualityEligible: $layout['two_run_quality_eligible'], fallOffTilt: $layout['fall_off_tilt']);
            $easyDays = count(array_filter($days, static fn (array $day): bool => $day['session_type'] === SessionType::Easy));
            foreach ($days as $day) {
                $shape = [$day['session_type'], $easyDays, $week['multiplier'], $day['fall_off_tilt'] ?? null, $race instanceof RaceGoal ? null : $week['phase']];
                $key = json_encode($shape, JSON_THROW_ON_ERROR);
                $shapes[$key] = $shape;
                $sessions[] = $key;
                if ($day['session_type'] === SessionType::Race) {
                    $raceKm += SegmentGenerator::coreKmFor(SessionType::Race, 0, 0.0, 1.0, INF, $raceDistanceM);

                    continue;
                }
                $kmPerBaselineKm += SegmentGenerator::coreKmFor($day['session_type'], $easyDays, self::REFERENCE_BASELINE_KM, $week['multiplier'], INF, fallOffTilt: $day['fall_off_tilt'] ?? null) / self::REFERENCE_BASELINE_KM;
            }
        }

        return ['shapes' => $shapes, 'sessions' => $sessions, 'km_per_baseline_km' => $kmPerBaselineKm, 'race_km' => $raceKm];
    }

    private static function readinessLongRunKm(float $raceDistanceM): float
    {
        foreach (self::READINESS_LONG_RUN_BANDS as [$upTo, $km]) {
            if ($raceDistanceM <= $upTo) {
                return $km;
            }
        }

        return self::READINESS_LONG_RUN_MARATHON_KM;
    }

    private static function longRunShare(float $weeklyVolumeKm): float
    {
        foreach (self::LONG_RUN_SHARE_BANDS as [$below, $share]) {
            if ($weeklyVolumeKm < $below) {
                return $share;
            }
        }

        return self::LONG_RUN_SHARE_ABOVE_BANDS;
    }

    private static function raceBandCapKm(?RaceGoal $race): float
    {
        if (!$race instanceof RaceGoal || ! RaceSupport::forDistance((float) $race->distance_m)->dedicatedPreparation()) {
            return self::LONG_RUN_CAP_NO_RACE_KM;
        }

        foreach (self::LONG_RUN_CAP_BANDS as [$below, $cap]) {
            if ((float) $race->distance_m < $below) {
                return $cap;
            }
        }

        return RaceSupport::isMarathonClass((float) $race->distance_m)
            ? self::LONG_RUN_CAP_MARATHON_KM
            : self::LONG_RUN_CAP_UP_TO_MARATHON_CLASS_KM;
    }

    /** INF when the athlete has no VDOT estimate, so only the band cap applies. */
    private function timeCapKm(User $user, Carbon $asOf): float
    {
        $paces = $this->paceCalculator->fromVdotResult($this->vdotEstimator->estimate($user, $this->fitnessDate($asOf)));

        if ($paces === null) {
            return INF;
        }

        return self::LONG_RUN_CAP_MINUTES * 60 / $paces['easy'];
    }
}

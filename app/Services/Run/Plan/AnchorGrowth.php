<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Enums\FallOffTilt;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Support\IsoWeek;
use App\Support\Numeric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The level a season's anchor grows to once the athlete has held more than it
 * for three steady weeks. Each week is read against what the plan asked from
 * that level before the thirty-minute floors, so running a Build ramp
 * exactly as written is never mistaken for outgrowing it. See
 * `docs/decisions/the-anchor-grows-after-three-steady-weeks.md`.
 *
 * @phpstan-import-type WeekLayout from TrainingBaseline
 */
final readonly class AnchorGrowth
{
    public const int STEADY_WEEKS = 3;

    /** The share of a week's prescribed distance that still counts as running it. */
    private const float STEADY_SHARE = 0.90;

    /** The most the next training week may ask for, as a share of the week the athlete held. */
    private const float MAX_STEP = 1.20;

    private const float LEVEL_SEARCH_STEP_KM = 0.1;

    public function __construct(
        private TrainingBaseline $baseline,
        private PlanAdapter $adapter,
        private ResolveActiveRaceAction $activeRace,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ResolveTrailingWeeksAction $trailingWeeks,
    ) {
    }

    /** The same rule reading a projection. */
    public function reading(PlanProjection $projection): self
    {
        return new self($this->baseline->reading($projection), $this->adapter->reading($projection), $projection->activeRace, $projection->sessions, $projection->weeks);
    }

    /** The weekly km the season should now be anchored at, or null when it stays where it is. */
    public function levelKm(User $user, Season $season, Carbon $today): ?float
    {
        $currentKm = $season->levelKm();
        if ($currentKm <= 0.0 || $season->increases_held || $season->return_level_km !== null) {
            return null;
        }

        $weeks = $this->steadyWeeks($user, $season, $today);
        if (count($weeks) < self::STEADY_WEEKS) {
            return null;
        }

        $capKm = self::MAX_STEP * Numeric::float(collect($weeks)->median('ran_km'));
        $levelKm = round($currentKm * Numeric::float(collect($weeks)->median('share_of_level')), 2);
        if ($levelKm <= $currentKm) {
            return null;
        }
        $race = ($this->activeRace)($user->id);
        $week = $this->nextTrainingWeek($race, $season, $today->copy()->startOfWeek(Carbon::MONDAY));
        if ($week === null) {
            return null;
        }

        $days = null;
        while ($levelKm > $currentKm) {
            $baseline = $this->baseline->forSeason($user, $today, self::at($season, $levelKm));
            $days ??= $this->daysOf($week, $baseline, $this->baseline->weekLayout($user, $today), $race);
            if (self::weekKm($days, $week['multiplier'], $baseline, $race) <= $capKm) {
                return $levelKm;
            }
            $levelKm = round($levelKm - self::LEVEL_SEARCH_STEP_KM, 2);
        }

        return null;
    }

    /**
     * The sessions of the season's next training week, the same at every level.
     *
     * @param  array{week_start: Carbon, phase: PlanPhase, zone: string, ...}  $week
     * @param  array{sessions_per_week: int, self_scaled: bool, ...}  $baseline
     * @param  WeekLayout  $layout
     * @return array<string, array{phase: PlanPhase, session_type: SessionType, fall_off_tilt?: FallOffTilt}>
     */
    private function daysOf(array $week, array $baseline, array $layout, ?RaceGoal $race): array
    {
        return WeekPlanBuilder::build($week['week_start'], $week['phase'], $baseline['sessions_per_week'], [], $race instanceof RaceGoal ? (float) $race->distance_m : null, $baseline['self_scaled'], preferredOffsets: $layout['run_days'], preferredLongOffset: $layout['long_run_day'], projectedRaceSeconds: $layout['projected_race_seconds'], raceDate: $race?->race_date, zone: $week['zone'], twoRunQualityEligible: $layout['two_run_quality_eligible'], fallOffTilt: $layout['fall_off_tilt']);
    }

    /**
     * @param  array<string, array{phase: PlanPhase, session_type: SessionType, fall_off_tilt?: FallOffTilt}>  $days
     * @param  array{long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, easy_floor_km: float|null, ...}  $baseline
     */
    private static function weekKm(array $days, float $multiplier, array $baseline, ?RaceGoal $race): float
    {
        $raceDistanceM = $race instanceof RaceGoal ? (float) $race->distance_m : null;
        $easyDays = count(array_filter($days, static fn (array $day): bool => $day['session_type'] === SessionType::Easy));

        return round(array_sum(array_map(
            static fn (array $day): float => SegmentGenerator::coreKmFor($day['session_type'], $easyDays, $baseline['long_run_km'], $multiplier, $baseline['long_run_cap_km'], $raceDistanceM, $baseline['long_run_progression_cap_km'], $day['fall_off_tilt'] ?? null, easyFloorKm: $baseline['easy_floor_km'], phase: $day['phase']),
            $days,
        )), 2);
    }

    /** @return array{week_start: Carbon, phase: PlanPhase, zone: string, multiplier: float}|null */
    private function nextTrainingWeek(?RaceGoal $race, Season $season, Carbon $weekStart): ?array
    {
        if (! $race instanceof RaceGoal) {
            return ['week_start' => $weekStart, 'phase' => PlanPhase::Build, 'zone' => PhaseSchedule::ZONE_GENERAL, 'multiplier' => 1.0];
        }

        $weeks = PhaseSchedule::forRace($season->starts_at, $race->race_date, (float) $race->distance_m);
        $multipliers = PhaseSchedule::volumeMultipliers(array_column($weeks, 'phase'), zones: array_column($weeks, 'zone'));
        foreach ($weeks as $i => $week) {
            if ($week['week_start']->gte($weekStart) && ! in_array($week['phase'], [PlanPhase::Deload, PlanPhase::Taper], true)) {
                return [...$week, 'multiplier' => $multipliers[$i]];
            }
        }

        return null;
    }

    /**
     * The latest unbroken run of steady weeks since the anchor last moved,
     * newest first. A recovery week is passed over; a taper, a week with no
     * plan or snapshot, a short week and one run too hard each end it.
     *
     * @return list<array{ran_km: float, share_of_level: float}>
     */
    private function steadyWeeks(User $user, Season $season, Carbon $today): array
    {
        $currentWeek = $today->copy()->startOfWeek(Carbon::MONDAY);
        $since = $season->starts_at->max($season->anchor_moved_on ?? $season->starts_at);
        if ($since->diffInWeeks($currentWeek) < self::STEADY_WEEKS) {
            return [];
        }

        $from = $currentWeek->copy()->subWeeks(self::STEADY_WEEKS * 2)->max($since);
        $rowsByWeek = ($this->plannedSessions)($user->id, $from->toDateString(), $currentWeek->copy()->subDay()->toDateString())
            ->groupBy(static fn (PlannedSession $row): string => $row->weekStartDay());
        $ranKmByWeek = ($this->trailingWeeks)($user->id, $today->toDateString(), ResolveTrailingWeeksAction::MAX_WEEKS)
            ->mapWithKeys(static fn (WeeklySnapshot $week): array => [IsoWeek::mondayOf($week->weekEndingDay()) => (float) $week->distance_km]);
        [$phaseByWeek] = PlanRenderer::weekPhasesAndMultipliers($rowsByWeek, $season->race_goal_id === null);

        $steady = [];
        for ($week = $currentWeek->copy()->subWeek(); $week->gte($from) && count($steady) < self::STEADY_WEEKS; $week->subWeek()) {
            $rows = $rowsByWeek->get($week->toDateString());
            $phase = $phaseByWeek->get($week->toDateString());
            if ($phase === PlanPhase::Deload) {
                continue;
            }
            $ranKm = $ranKmByWeek->get($week->toDateString());
            if ($rows === null || $ranKm === null || $phase === PlanPhase::Taper || ! $this->ranAsAsked($user, $week, $rows, $ranKm)) {
                break;
            }
            $levelKm = Numeric::float($rows->sum('unfloored_km'));
            if ($levelKm <= 0.0 || $rows->contains(static fn (PlannedSession $row): bool => $row->session_type !== SessionType::Rest && $row->unfloored_km === null)) {
                break;
            }
            $steady[] = ['ran_km' => $ranKm, 'share_of_level' => $ranKm / $levelKm];
        }

        return $steady;
    }

    /** @param  Collection<int, PlannedSession>  $rows */
    private function ranAsAsked(User $user, Carbon $weekStart, Collection $rows, float $ranKm): bool
    {
        $askedKm = Numeric::float($rows->sum('prescribed_km'));
        if ($askedKm <= 0.0 || $ranKm < $askedKm * self::STEADY_SHARE) {
            return false;
        }
        $execution = $this->adapter->weekExecution($user, $weekStart);

        return ! PlanAdapter::ranTooHard($execution['ragged'], $execution['egregious_easy']);
    }

    private static function at(Season $season, float $levelKm): Season
    {
        return (clone $season)->fill([
            'anchor_weekly_volume_km' => $levelKm,
            'volume_floor_km' => $season->volume_floor_km === null ? null : $levelKm,
        ]);
    }
}

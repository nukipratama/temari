<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Support\Numeric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The level a season's anchor grows to once the athlete has held more than it
 * for three steady weeks. Each week is read against what the plan asks from
 * the current level before the thirty-minute floors, so running a Build ramp
 * exactly as written is never mistaken for outgrowing it. See
 * `docs/decisions/the-anchor-grows-after-three-steady-weeks.md`.
 */
final readonly class AnchorGrowth
{
    private const int STEADY_WEEKS = 3;

    /** The share of a week's prescribed distance that still counts as running it. */
    private const float STEADY_SHARE = 0.90;

    /** The most the next training week may ask for, as a share of the week the athlete held. */
    private const float MAX_STEP = 1.20;

    private const float LEVEL_SEARCH_STEP_KM = 0.1;

    public function __construct(
        private TrainingBaseline $baseline,
        private PlanAdapter $adapter,
        private ResolveActiveRaceAction $activeRace,
    ) {
    }

    /** The weekly km the season should now be anchored at, or null when it stays where it is. */
    public function levelKm(User $user, Season $season, Carbon $today): ?float
    {
        $currentKm = max((float) $season->anchor_weekly_volume_km, (float) $season->volume_floor_km);
        if ($currentKm <= 0.0 || $season->increases_held || $season->return_level_km !== null) {
            return null;
        }

        $weeks = $this->steadyWeeks($user, $season, $today);
        if (count($weeks) < self::STEADY_WEEKS) {
            return null;
        }

        $capKm = self::MAX_STEP * Numeric::float(collect($weeks)->median('ran_km'));
        $levelKm = round($currentKm * Numeric::float(collect($weeks)->median('share_of_level')), 2);
        while ($levelKm > $currentKm) {
            $nextWeekKm = $this->nextTrainingWeekKm($user, self::at($season, $levelKm), $today);
            if ($nextWeekKm === null) {
                return null;
            }
            if ($nextWeekKm <= $capKm) {
                return $levelKm;
            }
            $levelKm = round($levelKm - self::LEVEL_SEARCH_STEP_KM, 2);
        }

        return null;
    }

    /** What the season's next Base, Build or Peak week asks for, or null once only recovery and taper are left. */
    private function nextTrainingWeekKm(User $user, Season $season, Carbon $today): ?float
    {
        $race = ($this->activeRace)($user->id);
        $week = $this->nextTrainingWeek($race, $season, $today->copy()->startOfWeek(Carbon::MONDAY));
        if ($week === null) {
            return null;
        }

        $baseline = $this->baseline->forSeason($user, $today, $season);
        $layout = $this->baseline->weekLayout($user, $today);
        $raceDistanceM = $race instanceof RaceGoal ? (float) $race->distance_m : null;
        $days = WeekPlanBuilder::build($week['week_start'], $week['phase'], $baseline['sessions_per_week'], [], $raceDistanceM, $baseline['self_scaled'], preferredOffsets: $layout['run_days'], preferredLongOffset: $layout['long_run_day'], projectedRaceSeconds: $layout['projected_race_seconds'], raceDate: $race?->race_date, zone: $week['zone'], twoRunQualityEligible: $layout['two_run_quality_eligible'], fallOffTilt: $layout['fall_off_tilt']);
        $easyDays = count(array_filter($days, static fn (array $day): bool => $day['session_type'] === SessionType::Easy));

        return round(array_sum(array_map(
            static fn (array $day): float => SegmentGenerator::coreKmFor($day['session_type'], $easyDays, $baseline['long_run_km'], $week['multiplier'], $baseline['long_run_cap_km'], $raceDistanceM, $baseline['long_run_progression_cap_km'], $day['fall_off_tilt'] ?? null, easyFloorKm: $baseline['easy_floor_km']),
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
        $rowsByWeek = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$from->toDateString(), $currentWeek->copy()->subDay()->toDateString()])
            ->orderBy('date')
            ->get()
            ->groupBy(static fn (PlannedSession $row): string => $row->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString());
        $ranKmByWeek = WeeklySnapshot::query()
            ->where('user_id', $user->id)
            ->whereBetween('week_ending', [$from->toDateString(), $currentWeek->copy()->subDay()->toDateString()])
            ->get(['week_ending', 'distance_km'])
            ->mapWithKeys(static fn (WeeklySnapshot $week): array => [$week->week_ending->copy()->startOfWeek(Carbon::MONDAY)->toDateString() => (float) $week->distance_km]);
        $baseline = $this->baseline->forSeason($user, $today, $season);
        [$phaseByWeek] = PlanRenderer::weekPhasesAndMultipliers($rowsByWeek, $baseline['self_scaled']);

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
            $levelKm = self::weekKmAtLevel($rows, $baseline);
            if ($levelKm <= 0.0) {
                break;
            }
            $steady[] = ['ran_km' => $ranKm, 'share_of_level' => $ranKm / $levelKm];
        }

        return $steady;
    }

    /**
     * The week's km at the current level before the floors. A week written under other settings or
     * another race is held to what it asked for then, less the share the floors add, read off the
     * days still holding their original ask: an eased or unscored day says nothing about the settings.
     *
     * @param  Collection<int, PlannedSession>  $rows
     * @param  array{long_run_km: float, long_run_cap_km: float, long_run_progression_cap_km: float, self_scaled: bool, easy_floor_km: float|null, ...}  $baseline
     */
    private static function weekKmAtLevel(Collection $rows, array $baseline): float
    {
        $unflooredKm = array_sum(PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled']));
        $flooredKmByDate = PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);
        $asWritten = $rows->filter(static fn (PlannedSession $row): bool => $row->prescribed_km > 0.0 && $row->clamped_km === null);
        $flooredKm = Numeric::float($asWritten->sum(static fn (PlannedSession $row): float => $flooredKmByDate[$row->date->toDateString()]));

        return $flooredKm <= 0.0 ? $unflooredKm : max($unflooredKm, Numeric::float($asWritten->sum('prescribed_km')) * $unflooredKm / $flooredKm);
    }

    /** @param  Collection<int, PlannedSession>  $rows */
    private function ranAsAsked(User $user, Carbon $weekStart, Collection $rows, float $ranKm): bool
    {
        $askedKm = Numeric::float($rows->sum('prescribed_km'));
        if ($askedKm <= 0.0 || $ranKm < $askedKm * self::STEADY_SHARE) {
            return false;
        }
        $execution = $this->adapter->executionBetween($user, $weekStart, $weekStart->copy()->addDays(6));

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

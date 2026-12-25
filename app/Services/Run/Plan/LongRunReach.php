<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveRecentLongestRunAction;
use App\Enums\PlanPhase;
use App\Enums\RaceSupport;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Whether the longest run before race day falls short of the race, and the later race day that would
 * let it get there. See `docs/decisions/a-goal-out-of-reach-is-said-with-a-way-forward.md`.
 */
final readonly class LongRunReach
{
    /** The share of the race, or of the plan's own longest run where that is shorter, the longest run has to reach. */
    private const float ENOUGH_SHARE = 0.9;

    private const int LATEST_WEEKS = 16;

    public function __construct(
        private PlanForecast $forecast,
        private TrainingBaseline $baseline,
        private ResolveRecentLongestRunAction $longestRun,
    ) {
    }

    /**
     * @param  array{longest_run_km: float, ...}|null  $following  {@see PlanForecast::following()} for the same season and day, read here when left out
     * @return array{km: float, tapering: bool}|null null when the plan gets the athlete far enough, or never aims for the race's distance
     */
    public function shortfall(User $user, Season $season, RaceGoal $race, Carbon $today, ?array $following = null): ?array
    {
        if (! self::isMeasured($season, $race, $today)) {
            return null;
        }
        $following ??= $this->forecast->following($user, $season, $today);
        if ($following === null) {
            return null;
        }

        $seasonDays = (int) $season->starts_at->copy()->startOfDay()->diffInDays($today->copy()->startOfDay());
        $km = max($following['longest_run_km'], round((($this->longestRun)($user->id, $today, $seasonDays) ?? 0.0) / 1000, 1));
        if ($km >= round(self::ENOUGH_SHARE * $this->aimKm($user, $race, $today), 2)) {
            return null;
        }

        return ['km' => $km, 'tapering' => self::tapering($season, $race, $today)];
    }

    /**
     * A race day whole weeks later by which the long run gets all the way, found by planning toward it.
     * Null when none in the next {@see self::LATEST_WEEKS} weeks does.
     *
     * @return array{race_date: string, long_run_km: float}|null
     */
    public function laterRace(User $user, Season $season, RaceGoal $race, Carbon $today): ?array
    {
        $aimKm = $this->aimKm($user, $race, $today);
        $reachesOn = $this->forecast->reaching($user, $season, $today, $aimKm);
        $reaches = static fn (int $weeks): bool => $reachesOn(self::movedBy($race, $weeks));

        $tooSoon = 0;
        $farEnough = self::LATEST_WEEKS;
        if (! $reaches($farEnough)) {
            return null;
        }
        while ($farEnough - $tooSoon > 1) {
            $weeks = intdiv($tooSoon + $farEnough, 2);
            if ($reaches($weeks)) {
                $farEnough = $weeks;
            } else {
                $tooSoon = $weeks;
            }
        }

        return ['race_date' => self::movedBy($race, $farEnough)->race_date->toDateString(), 'long_run_km' => $aimKm];
    }

    /** Whether the longest run is held against the race at all, which takes no forecast to tell. */
    public static function isMeasured(Season $season, RaceGoal $race, Carbon $today): bool
    {
        return $race->distance_m <= RaceSupport::MARATHON_CLASS_ABOVE_M && ! $season->increases_held && ! $today->gt($race->race_date);
    }

    /** Whether the athlete still has a choice of race day. */
    public static function mayMove(RaceGoal $race, Carbon $today): bool
    {
        return $race->date_kept_at === null && ! $race->inRaceWeek($today);
    }

    private static function movedBy(RaceGoal $race, int $weeks): RaceGoal
    {
        return (clone $race)->fill(['race_date' => $race->race_date->copy()->addWeeks($weeks)->toDateString()]);
    }

    /** The race's distance, or the longest run the plan ever asks this athlete for when that is shorter. */
    private function aimKm(User $user, RaceGoal $race, Carbon $today): float
    {
        return floor(min($race->distance_m / 1000, $this->baseline->longRunCapKm($race, $user, $today)) * 10) / 10;
    }

    private static function tapering(Season $season, RaceGoal $race, Carbon $today): bool
    {
        $monday = $today->copy()->startOfWeek(Carbon::MONDAY);

        return array_any(
            PhaseSchedule::forRace($season->starts_at, $race->race_date, (float) $race->distance_m),
            static fn (array $week): bool => $week['phase'] === PlanPhase::Taper && $week['week_start']->isSameDay($monday),
        );
    }
}

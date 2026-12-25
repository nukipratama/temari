<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the plan will ask for in each week ahead of an athlete who follows it: every Monday is planned
 * by the regeneration's own rules from a {@see PlanProjection} of the weeks before it, run as asked.
 * Writes nothing. See `docs/decisions/the-weeks-ahead-are-a-forecast-of-following-the-plan.md`.
 *
 * @phpstan-type Baseline array{sessions_per_week: int, weekly_volume_km: float, long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, self_scaled: bool, easy_floor_km: float|null}
 */
final readonly class PlanForecast
{
    public function __construct(
        private PlanInputsGatherer $gatherer,
        private SeasonService $seasonService,
        private TrainingBaseline $baseline,
        private Periodizer $periodizer,
        private ResolveTrailingWeeksAction $trailingWeeks,
        private ResolveActiveRaceAction $activeRace,
    ) {
    }

    /**
     * The km of each week ahead by its Monday, from next week to the season's last, and the longest
     * run behind the athlete when the season's last day starts. A `$movedRace`, the active race with a
     * date not yet saved, is forecast as if it were saved today.
     *
     * @return array{km_by_week: array<string, float>, longest_run_km: float}|null null with no plan to follow
     */
    public function following(User $user, Season $season, Carbon $today, ?RaceGoal $movedRace = null): ?array
    {
        $today = $today->copy()->startOfDay();
        $rows = $this->rowsByDate($user, $season, $today);

        return $this->simulate($user, $season, $today, $rows, $this->gatherer->forSeason($user, $today, $season), $movedRace);
    }

    /**
     * Whether following the plan toward a race date not yet saved brings the longest run before it to
     * `$km`. One reading of today serves every date asked about.
     *
     * @return Closure(RaceGoal): bool
     */
    public function reaching(User $user, Season $season, Carbon $today, float $km): Closure
    {
        $today = $today->copy()->startOfDay();
        $rows = $this->rowsByDate($user, $season, $today);
        $known = $this->gatherer->forSeason($user, $today, $season);

        return fn (RaceGoal $movedRace): bool => ($this->simulate($user, $season, $today, $rows, $known, $movedRace, $km)['longest_run_km'] ?? 0.0) >= $km;
    }

    /**
     * @param  Collection<string, PlannedSession>  $rows
     * @param  PlanInputs  $known  the inputs as they stand today, under the race as saved
     * @param  float  $enoughKm  the longest run past which the weeks left no longer matter
     * @return array{km_by_week: array<string, float>, longest_run_km: float}|null
     */
    private function simulate(User $user, Season $season, Carbon $today, Collection $rows, PlanInputs $known, ?RaceGoal $movedRace, float $enoughKm = INF): ?array
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $season = clone $season;
        $projection = $this->projectionFrom($user, $today, $rows, $movedRace ?? ($this->activeRace)($user->id));
        if ($projection->week($weekStart)->isEmpty()) {
            return null;
        }

        $baseline = $this->baseline->reading($projection);
        $seasons = $this->seasonService->reading($projection);
        $gatherer = $this->gatherer->reading($projection);
        if ($movedRace instanceof RaceGoal) {
            $season->fill(['ends_at' => $movedRace->race_date]);
            $seasons->projectLevel($season, $user, $today);
            $known = $this->gatherer->withMovedRace($user, $season, $known, $movedRace);
            $projection->plan($this->periodizer->weekSessions($known));
        }
        $this->follow($projection, $baseline, $user, $season, $weekStart);

        $kmByWeek = [];
        for ($monday = $weekStart->copy()->addWeek(); $monday->lte($season->ends_at); $monday->addWeek()) {
            if ($projection->longestRunKmBefore($season->ends_at) >= $enoughKm) {
                break;
            }
            $seasons->projectLevel($season, $user, $monday);
            $projection->plan($this->periodizer->weekSessions($gatherer->atWeek($user, $monday, $season, $known)));
            $kmByWeek[$monday->toDateString()] = round(array_sum(self::kmByDate($projection->week($monday), $baseline->forSeason($user, $monday, $season))), 1);
            $this->follow($projection, $baseline, $user, $season, $monday);
        }

        return ['km_by_week' => $kmByWeek, 'longest_run_km' => $projection->longestRunKmBefore($season->ends_at)];
    }

    /** @return Collection<string, PlannedSession> */
    private function rowsByDate(User $user, Season $season, Carbon $today): Collection
    {
        return $this->gatherer->seasonRows($user, $today, $season)->toBase()
            ->keyBy(static fn (PlannedSession $row): string => $row->day())
            ->map(static fn (PlannedSession $row): PlannedSession => ProjectedSession::from($row));
    }

    /** @param  Collection<string, PlannedSession>  $rows */
    private function projectionFrom(User $user, Carbon $today, Collection $rows, ?RaceGoal $race): PlanProjection
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $runs = ActivityDetail::query()
            ->forUser($user->id)
            ->where('start_date_local', '>=', $today->copy()->subDays(TrainingBaseline::RECENT_RUN_WINDOW_DAYS + Carbon::DAYS_PER_WEEK))
            ->where('start_date_local', '<', $today->copy()->addDay())
            ->get(['activity_details.start_date_local', 'activity_details.distance'])
            ->map(static fn (ActivityDetail $run): array => ['date' => (string) $run->start_date_local?->toDateString(), 'distance_m' => (float) $run->distance]);

        return new PlanProjection(
            $user,
            $today,
            $rows->map(static fn (PlannedSession $row): PlannedSession => clone $row),
            ($this->trailingWeeks)($user->id, $today->toDateString(), TrainingBaseline::ESTABLISHED_LEVEL_WEEKS)->toBase()->filter(static fn (WeeklySnapshot $week): bool => $week->week_ending->lt($weekStart))->values(),
            array_values($runs->all()),
            $race,
        );
    }

    /**
     * Runs what is left of a week as asked, each day sized by the runs before it, then closes the week.
     * A skipped day and one that passed without its run settle the way the scorer settles them.
     */
    private function follow(PlanProjection $projection, TrainingBaseline $baseline, User $user, Season $season, Carbon $weekStart): void
    {
        $week = $projection->week($weekStart);
        $askedKmByDate = null;
        $unflooredKmByDate = [];
        $longestM = null;
        foreach ($week as $row) {
            if ($row->status !== PlannedSessionStatus::Planned) {
                continue;
            }
            $date = $row->day();
            $before = ($projection->longestRun)($user->id, $row->date, TrainingBaseline::RECENT_RUN_WINDOW_DAYS);
            if ($askedKmByDate === null || $before !== $longestM) {
                $longestM = $before;
                $sized = $baseline->forSeason($user, $row->date, $season);
                $askedKmByDate = self::kmByDate($week, $sized);
                $unflooredKmByDate = PlanRenderer::unflooredKmByDate($week, $sized);
            }
            $ranKm = $projection->ranKmOn($date);
            $askedKm = EffectiveSession::of($row, $askedKmByDate[$date])->coreKm;
            $missed = $date < $projection->knownOn->toDateString() && $ranKm <= 0.0 && $row->session_type !== SessionType::Rest;
            if ($row->isExcused() || $missed) {
                $row->fill([
                    'status' => $row->isExcused() ? PlannedSessionStatus::Skip : PlannedSessionStatus::Missed,
                    'distance_score' => $row->isExcused() ? null : 0,
                    'prescribed_km' => $askedKm,
                    'unfloored_km' => $unflooredKmByDate[$date],
                ]);

                continue;
            }
            $projection->follow($row, $askedKm, $unflooredKmByDate[$date], $ranKm > 0.0);
        }
        $projection->closeWeek($weekStart);
    }

    /**
     * @param  Collection<int, PlannedSession>  $week
     * @param  Baseline  $baseline
     * @return array<string, float>
     */
    private static function kmByDate(Collection $week, array $baseline): array
    {
        return PlanRenderer::plannedKmByDate($week, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);
    }
}

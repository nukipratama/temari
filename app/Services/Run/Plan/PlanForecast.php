<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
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
    /** Past the eight weeks of growth and the 26 of the return ramp the rules look back over. */
    private const int HISTORY_WEEKS = 26;

    public function __construct(
        private PlanInputsGatherer $gatherer,
        private SeasonService $seasonService,
        private TrainingBaseline $baseline,
        private Periodizer $periodizer,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ResolveTrailingWeeksAction $trailingWeeks,
    ) {
    }

    /** @return array<string, float> the week's Monday => km, from next week to the season's last */
    public function weeks(User $user, Season $season, Carbon $today): array
    {
        $today = $today->copy()->startOfDay();
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $known = $this->gatherer->forSeason($user, $today, $season);
        $projection = $this->projectionFrom($user, $season, $today);
        if ($projection->week($weekStart)->isEmpty()) {
            return [];
        }

        $season = clone $season;
        $baseline = $this->baseline->reading($projection);
        $seasons = $this->seasonService->reading($projection);
        $gatherer = $this->gatherer->reading($projection);
        $this->follow($projection, $baseline, $user, $season, $weekStart);

        $kmByWeek = [];
        for ($monday = $weekStart->copy()->addWeek(); $monday->lte($season->ends_at); $monday->addWeek()) {
            $seasons->projectLevel($season, $user, $monday);
            $projection->plan($this->periodizer->weekSessions($gatherer->atWeek($user, $monday, $season, $known)));
            $kmByWeek[$monday->toDateString()] = round(array_sum(self::kmByDate($projection->week($monday), $baseline->forSeason($user, $monday, $season))), 1);
            $this->follow($projection, $baseline, $user, $season, $monday);
        }

        return $kmByWeek;
    }

    private function projectionFrom(User $user, Season $season, Carbon $today): PlanProjection
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $rows = ($this->plannedSessions)($user->id, $season->starts_at->min($today->copy()->subDays(42))->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), $weekStart->copy()->addWeeks(Periodizer::HORIZON_WEEKS - 1)->addDays(6)->toDateString());
        $runs = ActivityDetail::query()
            ->forUser($user->id)
            ->where('start_date_local', '>=', $today->copy()->subDays(TrainingBaseline::RECENT_RUN_WINDOW_DAYS + Carbon::DAYS_PER_WEEK))
            ->where('start_date_local', '<', $today->copy()->addDay())
            ->get(['activity_details.start_date_local', 'activity_details.distance'])
            ->map(static fn (ActivityDetail $run): array => ['date' => (string) $run->start_date_local?->toDateString(), 'distance_m' => (float) $run->distance]);

        return new PlanProjection(
            $user,
            $today,
            $rows->toBase()->mapWithKeys(static fn (PlannedSession $row): array => [$row->date->toDateString() => clone $row]),
            ($this->trailingWeeks)($user->id, $today->toDateString(), self::HISTORY_WEEKS)->toBase()->filter(static fn (WeeklySnapshot $week): bool => $week->week_ending->lt($weekStart))->values(),
            array_values($runs->all()),
        );
    }

    /** Runs what is left of a week as asked, each day sized by the runs before it, then closes the week. */
    private function follow(PlanProjection $projection, TrainingBaseline $baseline, User $user, Season $season, Carbon $weekStart): void
    {
        $week = $projection->week($weekStart);
        $askedKmByDate = null;
        $unflooredKmByDate = [];
        $longestM = null;
        foreach ($week as $row) {
            if ($row->status !== PlannedSessionStatus::Planned || $row->isExcused()) {
                continue;
            }
            $date = $row->date->toDateString();
            $before = ($projection->longestRun)($user->id, $row->date, TrainingBaseline::RECENT_RUN_WINDOW_DAYS);
            if ($askedKmByDate === null || $before !== $longestM) {
                $longestM = $before;
                $sized = $baseline->forSeason($user, $row->date, $season);
                $askedKmByDate = self::kmByDate($week, $sized);
                $unflooredKmByDate = PlanRenderer::unflooredKmByDate($week, $sized);
            }
            $ranKm = $projection->ranKmOn($date);
            $askedKm = EffectiveSession::of($row, $askedKmByDate[$date])->coreKm;
            if ($row->date->lt($projection->knownOn) && $ranKm <= 0.0 && $row->session_type !== SessionType::Rest) {
                $row->fill(['status' => PlannedSessionStatus::Missed, 'distance_score' => 0, 'prescribed_km' => $askedKm]);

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

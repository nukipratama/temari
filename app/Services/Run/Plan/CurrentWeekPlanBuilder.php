<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveSeasonAction;
use App\Enums\PlannedSessionStatus;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Home's "this week's plan" widget — the current week only, no lookahead,
 * with the same current-week volume projection as {@see PlanPageAssembler}
 * and its week total from {@see CurrentWeekKm}.
 * Both callers query the same trailing-history window, so
 * {@see PlanRenderer::weekPhasesAndMultipliers()} computes an identical
 * multiplier for the shared week.
 */
final readonly class CurrentWeekPlanBuilder
{
    public function __construct(
        private CurrentWeekKm $currentWeekKm,
        private ClampVoiceReader $clampVoiceReader,
        private WeekHardBudget $weekHardBudget,
        private ResolveSeasonAction $season,
    ) {
    }

    /**
     * @return array{phase: string, zone: string, planned_km_this_week: float, planned_km_eased_from: float|null, hard_budget: array{cap_minutes: int, spent_minutes: int, booked_minutes: int, left_minutes: int}|null, hard_bookings: list<array{date: string, minutes: int}>, missed_yesterday: string|null, race_today: array{name: string|null, distance_km: float, goal_time_sec: int|null}|null, days: array<int, array<string, mixed>>}|null
     */
    public function forUser(User $user, Carbon $today): ?array
    {
        $week = $this->currentWeekKm->forUser($user, $today);
        if ($week === null) {
            return null;
        }

        $currentWeekSessions = $week['sessions'];
        $baselineData = $week['baseline'];
        $race = $week['race'];
        $clamp = $week['clamp'];
        $resolvedStatuses = $week['statuses'];

        $overrideWeek = QualityOverride::shownWeek($user, $week['adaptation']);
        $overrideRaceBlocker = QualityOverride::raceBlocker($overrideWeek, $race);
        $overrideTakenOn = QualityOverride::takenOn($overrideWeek, $currentWeekSessions);

        $clampVoice = EffectiveSession::clampVoiceNeeded($clamp, $week['today_session'])
            ? $this->clampVoiceReader->clampVoiceFor($user, $today, $week['briefing']->historyLoading ? null : $week['briefing']->readinessAssessment)
            : null;

        $days = $currentWeekSessions->map(fn (PlannedSession $s): array => PlanRenderer::dayPayload(
            $s,
            $today,
            $clamp,
            $week['scale_by_date'],
            $week['race_distance_m'],
            $week['easy_days'],
            $baselineData['long_run_km'],
            $week['multiplier'],
            $baselineData['long_run_cap_km'],
            $week['paces'],
            $resolvedStatuses[$s->date->toDateString()] ?? PlannedSessionStatus::Planned,
            $week['activity_by_date'][$s->date->toDateString()] ?? null,
            $clampVoice,
            $race !== null && $s->date->isSameDay($race->race_date) ? $race->goal_time_sec : null,
            $baselineData['long_run_progression_cap_km'],
            $week['fallback_verdicts'][$s->date->toDateString()]['ran_anyway'] ?? null,
            $s->date->isSameDay($today) ? $week['briefing']->readinessAssessment : null,
            $user->runnerProfile?->easyHrCapBpm(),
            includeRecommendationToken: $s->date->isSameDay($today),
            easySlowEndSecPerKm: $week['easy_slow_end_sec_per_km'],
            overrideWeek: $overrideWeek,
            overrideTakenOn: $overrideTakenOn,
            overrideRaceBlocker: $overrideRaceBlocker,
            racePacingPosition: $race !== null && $s->date->isSameDay($race->race_date) ? $race->pacing_position : null,
            easyFloorKm: $baselineData['easy_floor_km'],
        ))->values()->all();

        $ranDates = array_map(strval(...), array_keys($week['activity_by_date']));
        $bookings = WeekHardBudget::bookings($currentWeekSessions, $today, $ranDates);

        return [
            'phase' => $week['phase']->value,
            'zone' => $this->zoneOf($user, $today, $race),
            'planned_km_this_week' => $week['total_km'],
            'planned_km_eased_from' => $week['eased_from_total_km'],
            'hard_budget' => $this->weekHardBudget->of($user, $today, $week['adaptation'], $currentWeekSessions, $ranDates),
            'hard_bookings' => array_map(
                static fn (string $date, int $minutes): array => ['date' => $date, 'minutes' => $minutes],
                array_keys($bookings),
                $bookings,
            ),
            'missed_yesterday' => SessionEditRules::movableYesterday($currentWeekSessions, $resolvedStatuses, $ranDates, $today),
            'race_today' => $race !== null && $race->race_date->isSameDay($today)
                ? ['name' => $race->name, 'distance_km' => $race->distance_m / 1000.0, 'goal_time_sec' => $race->goal_time_sec]
                : null,
            'days' => $days,
        ];
    }

    private function zoneOf(User $user, Carbon $today, ?RaceGoal $race): string
    {
        $season = $this->season->currentAsOf($user->id, $today);
        if ($season instanceof Season && $race instanceof RaceGoal && $season->race_goal_id === $race->id) {
            $season->setRelation('raceGoal', $race);
        }

        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $arcWeek = $season instanceof Season
            ? array_find(PhaseSchedule::forSeason($season), static fn (array $week): bool => $week['week_start']->isSameDay($weekStart))
            : null;

        return $arcWeek['zone'] ?? PhaseSchedule::ZONE_BLOCK;
    }
}

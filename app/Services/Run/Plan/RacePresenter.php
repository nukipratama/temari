<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\RaceOutcome;
use App\Enums\RaceSupport;
use App\Jobs\Run\PrepareForecastJob;
use App\Models\RaceGoal;
use App\Models\RaceGoalChange;
use App\Models\Season;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The stable race payload the Race page and later surfaces read.
 *
 * @phpstan-import-type Candidate from RaceOutcomeMatcher
 * @phpstan-import-type SplitPayload from PlannedSplit
 */
final readonly class RacePresenter
{
    public function __construct(
        private RaceAmbitionAssessor $ambition,
        private RaceOutcomeMatcher $matcher,
        private ForecastStore $forecasts,
        private SeasonService $seasons,
    ) {
    }

    /**
     * @return array{id: int, race_date: string, distance_m: int, goal_time_sec: int, name: string|null, target_kept: bool, date_kept: bool, race_week: bool, ran: bool, ambition: array<string, mixed>, support: array{mode: string, dedicated_preparation: bool, limitation: string|null}, history: list<array{kind: string, race_date: string|null, goal_time_sec: int|null, recorded_at: string}>}
     */
    public function present(User $user, RaceGoal $race): array
    {
        $support = RaceSupport::forDistance((float) $race->distance_m);

        return [
            'id' => $race->id,
            'race_date' => $race->race_date->toDateString(),
            'distance_m' => $race->distance_m,
            'goal_time_sec' => $race->goal_time_sec,
            'name' => $race->name,
            'target_kept' => $race->target_kept_at !== null,
            'date_kept' => $race->date_kept_at !== null,
            'race_week' => $race->inRaceWeek(Carbon::today()),
            'ran' => $this->matcher->wasRun($race),
            'ambition' => $this->ambition->assess($user, $race)->toArray(),
            'support' => [
                'mode' => $support->value,
                'dedicated_preparation' => $support->dedicatedPreparation(),
                'limitation' => $support->limitation(),
            ],
            'history' => array_values($race->changes->map(static fn (RaceGoalChange $change): array => [
                'kind' => $change->kind->value,
                'race_date' => $change->race_date?->toDateString(),
                'goal_time_sec' => $change->goal_time_sec,
                'recorded_at' => $change->created_at->toIso8601String(),
            ])->all()),
        ];
    }

    /**
     * The longest run before race day when it falls short of the race. Null when it gets far enough.
     *
     * @return array{km: float, tapering: bool}|null
     */
    public function longestRun(User $user, RaceGoal $race): ?array
    {
        $today = Carbon::today();
        $season = $this->seasons->peekCurrent($user, $today);

        return $season instanceof Season ? $this->forecasts->shortfall($user, $season, $race, $today) : null;
    }

    /**
     * The later race day to offer for that shortfall, while there is still a choice to make. Planning
     * toward several dates is {@see PrepareForecastJob}'s work: until it is done this says so.
     *
     * @return array{race_date: string, long_run_km: float}|'pending'|null
     */
    public function laterRace(User $user, RaceGoal $race): array|string|null
    {
        $today = Carbon::today();
        if (! LongRunReach::mayMove($race, $today)) {
            return null;
        }
        $season = $this->seasons->peekCurrent($user, $today);
        if (! $season instanceof Season || $this->forecasts->shortfall($user, $season, $race, $today) === null) {
            return null;
        }
        $known = $this->forecasts->knownLaterRace($user, $season, $today);
        if ($known === null) {
            PrepareForecastJob::dispatch($user->id);

            return 'pending';
        }

        return $known['answer'];
    }

    /**
     * The race's pacing position, the default where the athlete has set none,
     * whether it still takes a new one, and every position's splits.
     *
     * @return array{position: int, editable: bool, by_position: array<int, list<SplitPayload>>}
     */
    public function pacing(RaceGoal $race): array
    {
        return [
            'position' => $race->pacing_position ?? PacingStrategy::DEFAULT_POSITION,
            'editable' => $race->takesPacing(),
            'by_position' => PlanRenderer::splitsByPosition($race->distance_m, $race->goal_time_sec),
        ];
    }

    /**
     * A race that has passed, with its outcome and, while there is no confirmed result, the run to offer.
     *
     * @return array{id: int, race_date: string, distance_m: int, goal_time_sec: int, name: string|null, outcome: array{state: string, finish_time_sec: int|null, activity_id: int|null, recorded_at: string|null, suggestion: Candidate|null}}
     */
    public function presentPast(RaceGoal $race): array
    {
        $outcome = $race->outcome ?? RaceOutcome::Pending;

        return [
            'id' => $race->id,
            'race_date' => $race->race_date->toDateString(),
            'distance_m' => $race->distance_m,
            'goal_time_sec' => $race->goal_time_sec,
            'name' => $race->name,
            'outcome' => [
                'state' => $outcome->value,
                'finish_time_sec' => $race->finish_time_sec,
                'activity_id' => $race->outcome_activity_id,
                'recorded_at' => $race->outcome_recorded_at?->toIso8601String(),
                'suggestion' => $outcome === RaceOutcome::Confirmed ? null : $this->matcher->candidates($race)->first(),
            ],
        ];
    }
}

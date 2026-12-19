<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Actions\Run\Plan\ResolveRecentLongestRunAction;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Enums\IntentVerdict;
use App\Enums\PlannedSessionStatus;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Models\WeeklySnapshot;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What an athlete will have on record by a later week if they follow the plan: the rows, weeks and
 * runs the engine's rules read, held in memory and never saved. {@see PlanForecast} fills it in week
 * by week.
 */
final class PlanProjection
{
    public readonly ResolveActiveRaceAction $activeRace;

    public readonly ResolvePlannedSessionsAction $sessions;

    public readonly ResolveTrailingWeeksAction $weeks;

    public readonly ResolveRecentLongestRunAction $longestRun;

    /** @var array<string, array{ragged: int, egregious_easy: int, hot_days: list<array{date: string, session_type: string, over_cap_minutes: int}>}> */
    private array $executions = [];

    /**
     * @param  Carbon  $knownOn  today: fitness stays as it stands then
     * @param  Collection<string, PlannedSession>  $rows  keyed by Y-m-d
     * @param  Collection<int, WeeklySnapshot>  $snapshots  completed weeks, newest first
     * @param  list<array{date: string, distance_m: float}>  $runs
     */
    public function __construct(
        private readonly User $user,
        public readonly Carbon $knownOn,
        private Collection $rows,
        private Collection $snapshots,
        private array $runs,
        ?RaceGoal $race,
    ) {
        $this->activeRace = new ResolveActiveRaceAction();
        $this->activeRace->remember($user->id, $race);
        $this->sessions = new ResolvePlannedSessionsAction();
        $this->weeks = new ResolveTrailingWeeksAction();
        $this->longestRun = new ResolveRecentLongestRunAction();
        $this->refresh();
    }

    /** @return Collection<int, PlannedSession> */
    public function week(Carbon $weekStart): Collection
    {
        return ($this->sessions)($this->user->id, $weekStart->toDateString(), $weekStart->copy()->addDays(6)->toDateString());
    }

    /**
     * Puts a later week's plan in place of what the rows held, leaving the days the athlete fixed.
     *
     * @param  array<string, PlannedSession>  $rows  keyed by Y-m-d
     */
    public function plan(array $rows): void
    {
        foreach ($rows as $date => $row) {
            $this->rows[$date] = $row;
        }
        $this->refresh();
    }

    public function ranKmOn(string $date): float
    {
        return array_sum(array_column(array_filter($this->runs, static fn (array $run): bool => $run['date'] === $date), 'distance_m')) / 1000;
    }

    public function longestRunKmBefore(Carbon $day): float
    {
        $distances = array_column(array_filter($this->runs, static fn (array $run): bool => $run['date'] < $day->toDateString()), 'distance_m');

        return $distances === [] ? 0.0 : round(max($distances) / 1000, 1);
    }

    /** @return array<string, true> */
    public function ranDates(): array
    {
        return array_fill_keys(array_column($this->runs, 'date'), true);
    }

    /** Records a day run exactly as asked, graded the way such a day grades. */
    public function follow(PlannedSession $row, float $askedKm, float $unflooredKm, bool $alreadyRan): void
    {
        $hard = ($row->prescribed_hard_minutes ?? 0) > 0;
        $row->fill([
            'status' => PlannedSessionStatus::Done,
            'distance_score' => $askedKm > 0.0 ? 100 : null,
            'prescribed_km' => $askedKm,
            'unfloored_km' => $unflooredKm,
            'intent_verdict' => $hard ? IntentVerdict::Hit : null,
            'intent_evidence' => $hard ? ['quality_progression' => 'eligible'] : null,
        ]);
        if (! $alreadyRan && $askedKm > 0.0) {
            $this->runs[] = ['date' => $row->date->toDateString(), 'distance_m' => $askedKm * 1000];
            $this->longestRun->remember($this->user->id, $this->runs);
        }
    }

    /** Closes a week on the runs it holds. */
    public function closeWeek(Carbon $weekStart): void
    {
        $from = $weekStart->toDateString();
        $to = $weekStart->copy()->addDays(6)->toDateString();
        $distances = array_column(array_filter($this->runs, static fn (array $run): bool => $run['date'] >= $from && $run['date'] <= $to), 'distance_m');
        $this->snapshots = $this->snapshots
            ->prepend(new WeeklySnapshot(['user_id' => $this->user->id, 'week_ending' => $to, 'distance_km' => array_sum($distances) / 1000, 'runs' => count($distances)]))
            ->values();
        $this->refresh();
    }

    /**
     * A week still ahead holds no hot easy day; one already begun reads what was run, once.
     *
     * @param  callable(): array{ragged: int, egregious_easy: int, hot_days: list<array{date: string, session_type: string, over_cap_minutes: int}>}  $read
     * @return array{ragged: int, egregious_easy: int, hot_days: list<array{date: string, session_type: string, over_cap_minutes: int}>}
     */
    public function executionFrom(Carbon $start, callable $read): array
    {
        return $start->gt($this->knownOn)
            ? ['ragged' => 0, 'egregious_easy' => 0, 'hot_days' => []]
            : $this->executions[$start->toDateString()] ??= $read();
    }

    private function refresh(): void
    {
        $this->sessions->remember($this->user->id, '0000-01-01', '9999-12-31', new EloquentCollection($this->rows->sortKeys()->values()->all()));
        $this->weeks->remember($this->user->id, $this->snapshots);
        $this->longestRun->remember($this->user->id, $this->runs);
    }
}

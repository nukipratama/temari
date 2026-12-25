<?php

declare(strict_types=1);

use App\Enums\SeasonPerformance;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Services\Run\Plan\ForecastStore;
use App\Services\Run\Plan\LongRunReach;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanForecast;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Expression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    Queue::fake();
});
afterEach(fn () => Carbon::setTestNow());

/** @return array{User, Season, RaceGoal} an athlete whose longest run falls short of their half marathon */
function forecastStoreAthlete(): array
{
    $user = forecastAthlete(array_fill(0, 20, 15.0), 3, 21_097, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    app()->forgetScopedInstances();

    return [$user, Season::query()->where('user_id', $user->id)->sole(), RaceGoal::query()->where('user_id', $user->id)->sole()];
}

/**
 * @param  Closure(): mixed  $work
 * @return list<string>
 */
function forecastQueries(Closure $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

/**
 * @param  list<string>  $queries
 * @return list<string>
 */
function forecastTables(array $queries): array
{
    preg_match_all('/(?:from|join) `(\w+)`/', implode("\n", $queries), $matches);

    return array_values(array_unique($matches[1]));
}

/** @param  Closure(): mixed  $work */
function forecastWorkedOut(Closure $work): bool
{
    return array_any(forecastQueries($work), static fn (string $query): bool => str_contains($query, 'max(`distance`)'));
}

it('answers as the forecast does, working it out once', function (): void {
    [$user, $season, $race] = forecastStoreAthlete();
    $today = Carbon::today();
    $forecast = app(PlanForecast::class)->following($user, $season, $today);
    app()->forgetScopedInstances();

    expect(app(ForecastStore::class)->following($user, $season, $today))->toBe($forecast)
        ->and(app(ForecastStore::class)->shortfall($user, $season, $race, $today))->toBe(app(LongRunReach::class)->shortfall($user, $season, $race, $today));

    app()->forgetScopedInstances();
    expect(forecastWorkedOut(fn (): ?array => app(ForecastStore::class)->following($user, $season, $today)))->toBeFalse()
        ->and(app(ForecastStore::class)->following($user, $season, $today))->toBe($forecast);
});

it('looks at every table the forecast and the later race are worked out from', function (): void {
    [$user, $season, $race] = forecastStoreAthlete();
    $today = Carbon::today();

    $workedOutFrom = forecastTables(forecastQueries(function () use ($user, $season, $race, $today): void {
        app(PlanForecast::class)->following($user, $season, $today);
        app(LongRunReach::class)->laterRace($user, $season, $race, $today);
    }));
    $lookedAt = forecastTables(forecastQueries(fn (): ?array => app(ForecastStore::class)->knownLaterRace($user, $season, $race, $today)));

    expect($workedOutFrom)->toContain('planned_sessions')->and(array_values(array_diff($workedOutFrom, $lookedAt)))->toBe([]);
});

it('knows no later race once anything it was worked out from changes, even within the same second', function (string $table, string $column, string|int|float|null|Expression $value): void {
    [$user, $season, $race] = forecastStoreAthlete();
    app(ForecastStore::class)->prepare($user, $season, $race, Carbon::today());
    expect(app(ForecastStore::class)->knownLaterRace($user, $season, $race, Carbon::today()))->not->toBeNull();

    $rows = DB::table($table)->when(
        $table === 'activity_details',
        fn ($query) => $query->whereIn('activity_id', DB::table('activities')->where('user_id', $user->id)->select('id'))->orderByDesc('start_date_local'),
        fn ($query) => $query->where('user_id', $user->id)->orderByDesc('id'),
    )->limit(1)->update([$column => $value]);

    expect($rows)->toBe(1)->and(app(ForecastStore::class)->knownLaterRace($user, $season, $race, Carbon::today()))->toBeNull();
})->with([
    'a planned day' => ['planned_sessions', 'skipped', 1],
    'the length of a run' => ['activity_details', 'distance', 9_876],
    'the zones of a run' => ['activity_details', 'stream_summary', '{"changed":true}'],
    'the race day' => ['race_goals', 'race_date', '2026-11-22'],
    'the season level' => ['seasons', 'anchor_weekly_volume_km', 14.2],
    'a week run' => ['weekly_snapshots', 'distance_km', 3.3],
    'the days to run on' => ['training_preferences', 'sessions_per_week', 4],
    'a confirmed effort' => ['performance_evidence', 'distance_m', 5_001],
]);

it('never runs the forecast to say what later race is known, and needs none where the longest run gets far enough', function (): void {
    [$user, $season, $race] = forecastStoreAthlete();
    $today = Carbon::today();

    expect(forecastWorkedOut(fn (): ?array => app(ForecastStore::class)->knownLaterRace($user, $season, $race, $today)))->toBeFalse()
        ->and(app(ForecastStore::class)->knownLaterRace($user, $season, $race, $today))->toBeNull();

    app(ForecastStore::class)->following($user, $season, $today);
    $shortRace = (clone $race)->fill(['distance_m' => 5_000]);

    expect(app(ForecastStore::class)->knownLaterRace($user, $season, $race, $today))->toBeNull()
        ->and(app(ForecastStore::class)->knownLaterRace($user, $season, $shortRace, $today))->toBe(['answer' => null]);
});

it('knows no later race on another day, and nothing of another athlete', function (): void {
    [$user, $season, $race] = forecastStoreAthlete();
    app(ForecastStore::class)->prepare($user, $season, $race, Carbon::today());

    expect(app(ForecastStore::class)->knownLaterRace($user, $season, $race, Carbon::tomorrow()))->toBeNull()
        ->and(app(ForecastStore::class)->knownLaterRace(User::factory()->create(), $season, $race, Carbon::today()))->toBeNull();
});

it('keeps no answer the plan changed under', function (): void {
    [$user, $season, $race] = forecastStoreAthlete();
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $race): void {
        if (! $changed && str_contains($query->sql, 'max(`distance`)')) {
            $changed = true;
            DB::table('race_goals')->where('id', $race->id)->update(['goal_time_sec' => 7_777]);
        }
    });

    app(ForecastStore::class)->following($user, $season, Carbon::today());
    DB::table('race_goals')->where('id', $race->id)->update(['goal_time_sec' => $race->goal_time_sec]);
    app()->forgetScopedInstances();

    expect($changed)->toBeTrue()
        ->and(forecastWorkedOut(fn (): ?array => app(ForecastStore::class)->following($user, $season, Carbon::today())))->toBeTrue();
});

it('works an answer out from the rows as they stand, whatever the request read before they changed', function (string $table, string $column, string|int|float $value): void {
    [$user, $season, $race] = forecastStoreAthlete();
    $today = Carbon::today();
    $store = app(ForecastStore::class);
    $before = app(PlanForecast::class)->following($user, $season, $today);

    DB::table($table)->when(
        $table === 'activity_details',
        fn ($query) => $query->whereIn('activity_id', DB::table('activities')->where('user_id', $user->id)->select('id')),
        fn ($query) => $query->where('user_id', $user->id),
    )->update([$column => $value]);
    $store->prepare($user, $season, $race, $today);

    app()->forgetScopedInstances();
    $following = app(PlanForecast::class)->following($user, $season, $today);
    app()->forgetScopedInstances();
    $laterRace = app(LongRunReach::class)->laterRace($user, $season, nonNull($race->fresh()), $today);

    expect($following)->not->toBe($before)
        ->and(forecastWorkedOut(fn (): ?array => app(ForecastStore::class)->following($user, $season, $today)))->toBeFalse()
        ->and(app(ForecastStore::class)->following($user, $season, $today))->toBe($following)
        ->and(app(ForecastStore::class)->knownLaterRace($user, $season, $race, $today))->toBe(['answer' => $laterRace]);
})->with([
    'the race' => ['race_goals', 'distance_m', 18_000],
    'the plan' => ['planned_sessions', 'skipped', 1],
    'the days to run on' => ['training_preferences', 'sessions_per_week', 5],
    'the runs' => ['activity_details', 'distance', 4_321],
]);

it('runs no forecast for a race the longest run is never held against, and answers as before', function (int $distanceM, bool $increasesHeld, string $today): void {
    [$user, $season, $race] = forecastStoreAthlete();
    DB::table('race_goals')->where('id', $race->id)->update(['distance_m' => $distanceM]);
    DB::table('seasons')->where('id', $season->id)->update(['increases_held' => $increasesHeld]);
    $season = nonNull($season->fresh());
    $race = nonNull($race->fresh());
    $today = Carbon::parse($today);
    $shortfall = 'unread';
    $laterRace = 'unread';

    $workedOut = forecastWorkedOut(function () use ($user, $season, $race, $today, &$shortfall, &$laterRace): void {
        $shortfall = app(ForecastStore::class)->shortfall($user, $season, $race, $today);
        $laterRace = app(ForecastStore::class)->knownLaterRace($user, $season, $race, $today);
    });

    expect($workedOut)->toBeFalse()
        ->and($shortfall)->toBeNull()->toBe(app(LongRunReach::class)->shortfall($user, $season, $race, $today))
        ->and($laterRace)->toBe(['answer' => null]);
})->with([
    'a marathon' => [42_195, false, '2026-09-21'],
    'a season holding its increases' => [21_097, true, '2026-09-21'],
    'a race day gone by' => [21_097, false, '2026-11-16'],
]);

it('still knows its answers once a page view or a settled record stamps the season with what no forecast reads', function (): void {
    [$user, $season, $race] = forecastStoreAthlete();
    app(ForecastStore::class)->prepare($user, $season, $race, Carbon::today());

    DB::table('seasons')->where('id', $season->id)->update([
        'under_ready_noted_at' => now(),
        'block_goals_appended_at' => now()->addMinute(),
        'process_pct' => 81,
        'performance_state' => SeasonPerformance::cases()[0]->value,
        'record_settled_at' => now(),
        'updated_at' => now()->addMinute(),
    ]);
    $season = nonNull($season->fresh());
    app()->forgetScopedInstances();

    expect(forecastWorkedOut(fn (): ?array => app(ForecastStore::class)->following($user, $season, Carbon::today())))->toBeFalse()
        ->and(app(ForecastStore::class)->knownLaterRace($user, $season, $race, Carbon::today()))->not->toBeNull();
});

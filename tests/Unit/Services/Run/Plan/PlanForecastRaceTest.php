<?php

declare(strict_types=1);

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolveSeasonAction;
use App\Enums\RaceChangeKind;
use App\Enums\RaceIntent;
use App\Models\ActivityDetail;
use App\Models\RaceGoal;
use App\Models\RaceGoalChange;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanForecast;
use App\Services\Run\Plan\RaceGoalService;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\TrainingBaseline;
use App\Support\Numeric;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function forecastLongestKm(User $user, ?RaceGoal $movedRace = null): float
{
    app()->forgetScopedInstances();

    return nonNull(app(PlanForecast::class)->following($user, app(SeasonService::class)->ensureCurrent($user, Carbon::today()), Carbon::today(), $movedRace))['longest_run_km'];
}

function forecastLongestRunKm(User $user, string $raceDate): float
{
    return round(Numeric::float(ActivityDetail::query()->forUser($user->id)->whereBetween('start_date_local', [Carbon::parse('2026-08-22'), Carbon::parse($raceDate)])->max('distance')) / 1000, 1);
}

it('says how far the longest run gets before race day, time trials included', function (float $weekKm, int $sessions, int $raceM, string $raceDate, int $fiveKSec, int $weeks): void {
    $user = forecastAthlete(array_fill(0, 20, $weekKm), $sessions, $raceM, $raceDate, $fiveKSec);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $longestKm = forecastLongestKm($user);

    forecastFollowed($user, $weeks);

    expect($longestKm)->toEqualWithDelta(forecastLongestRunKm($user, $raceDate), 0.1001);
})->with([
    'low-volume 15K with a time trial past its long run' => [10.0, 3, 15_000, '2026-11-15', 1_917, 8],
    'half' => [30.0, 4, 21_097, '2026-11-15', 1_500, 8],
]);

it('forecasts a race moved later the way the engine plans it once it is saved', function (int $raceM, int $weeksLater, string $today): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, $raceM, '2026-11-15', 1_917);
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    if (Carbon::parse($today)->gt($monday)) {
        forecastRunDays($user, $monday, Carbon::parse($today)->subDay());
    }
    Carbon::setTestNow(Carbon::parse($today)->setTime(8, 0));
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();
    $later = $race->race_date->copy()->addWeeks($weeksLater)->toDateString();
    $forecast = forecastLongestKm($user, (clone $race)->fill(['race_date' => $later]));

    app(RaceGoalService::class)->submit($user, ['race_date' => $later, 'distance_m' => $raceM, 'goal_time_sec' => $race->goal_time_sec], RaceIntent::Update);
    app()->forgetScopedInstances();
    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect($forecast)->toBe(forecastLongestKm($user));
})->with([
    '10K from a Monday' => [10_000, 4, '2026-09-21'],
    '10K from midweek' => [10_000, 6, '2026-09-24'],
    '15K' => [15_000, 5, '2026-09-21'],
    'half' => [21_097, 8, '2026-09-25'],
]);

it('holds the climb back after the race moved later', function (): void {
    $user = forecastAthlete([...array_fill(0, 16, 30.0), 18.0, 16.0, 14.0, 12.0], 4, 10_000, '2026-12-13');
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();
    RaceGoalChange::query()->create(['race_goal_id' => $race->id, 'user_id' => $user->id, 'kind' => RaceChangeKind::Postponed, 'race_date' => '2026-12-13', 'goal_time_sec' => $race->goal_time_sec]);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 6);

    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 5));
});

it('writes nothing for a race moved later, and leaves the request\'s own reads as they were', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    app()->forgetScopedInstances();
    $season = app(ResolveSeasonAction::class)->latest($user->id);
    $race = app(ResolveActiveRaceAction::class)($user->id);
    $before = app(PlanForecast::class)->following($user, nonNull($season), Carbon::today());
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (! str_starts_with($query->sql, 'select')) {
            $writes[] = $query->sql;
        }
    });

    app(PlanForecast::class)->following($user, nonNull($season), Carbon::today(), (clone nonNull($race))->fill(['race_date' => '2026-12-20']));

    expect($writes)->toBe([])
        ->and(nonNull($season)->isDirty())->toBeFalse()
        ->and(app(ResolveActiveRaceAction::class)($user->id))->toBe($race)
        ->and(nonNull($race)->race_date->toDateString())->toBe('2026-11-15')
        ->and(app(TrainingBaseline::class)->forUser($user, Carbon::today()))->toEqual($baseline)
        ->and(app(PlanForecast::class)->following($user, nonNull($season), Carbon::today()))->toBe($before);
});

it('leaves the saved race as it stands when it forecasts a later one', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $before = forecastFor($user);
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();

    forecastLongestKm($user, (clone $race)->fill(['race_date' => '2026-12-20']));

    expect($race->refresh()->race_date->toDateString())->toBe('2026-11-15')
        ->and(forecastFor($user))->toBe($before);
});

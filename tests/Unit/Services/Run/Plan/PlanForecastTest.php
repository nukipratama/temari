<?php

declare(strict_types=1);

use App\Models\ActivityDetail;
use App\Models\PerformanceEvidence;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanForecast;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TrainingBaseline;
use App\Support\Numeric;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

const FORECAST_RETURNING_WEEKS = [20.0, 20.0, 20.0, 20.0, 20.0, 20.0, 20.0, 20.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 6.0, 7.0, 8.0, 8.5, 9.0, 8.0];

it('matches what the engine later asks of an athlete who follows the plan, week by week through the block', function (array $weeksKm, int $sessions, ?int $raceM, ?string $raceDate, int $fiveKSec, int $weeks): void {
    $user = forecastAthlete(array_values(array_map(Numeric::float(...), $weeksKm)), $sessions, $raceM, $raceDate, $fiveKSec);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, $weeks);

    expectForecastHeld(array_slice($asked, 1), $forecast);
})->with([
    'low-volume 10K back from a break' => [FORECAST_RETURNING_WEEKS, 3, 10_000, '2026-12-13', 1_917, 12],
    'half' => [array_fill(0, 20, 32.0), 4, 21_097, '2027-01-03', 1_500, 15],
    'marathon' => [array_fill(0, 20, 45.0), 5, 42_195, '2027-01-17', 1_400, 17],
]);

it('runs a low-volume half runner\'s trial at 5K until the single-run cap of its week holds a 10K, as forecast through the 10K', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 15.0), 3, 21_097, '2026-12-13', 1_850);
    PerformanceEvidence::query()->where('user_id', $user->id)->update(['performed_on' => '2026-07-27']);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 12);

    $trials = PlannedSession::query()->where('user_id', $user->id)->orderBy('date')->get()
        ->filter(static fn (PlannedSession $session): bool => TimeTrial::isTrial($session->prescription_race_context))
        ->map(static function (PlannedSession $trial) use ($user): array {
            $monday = $trial->date->copy()->startOfWeek(Carbon::MONDAY);
            $longestM = Numeric::float(ActivityDetail::query()->forUser($user->id)->where('start_date_local', '>=', $monday->copy()->subDays(TrainingBaseline::RECENT_RUN_WINDOW_DAYS))->where('start_date_local', '<', $monday)->max('distance'));

            return [(int) ($trial->prescription_race_context['distance_m'] ?? 0), TrainingBaseline::progressionCapKm($longestM / 1000) >= 10.0];
        })->values()->all();

    expect($trials)->toBe([[5_000, false], [10_000, true]]);
    // The weeks after the 10K drift by up to 0.3 km whether or not the trial waits for the cap.
    expectForecastHeld(array_slice($asked, 1, 7), array_slice($forecast, 0, 7));
});

it('counts increases held for unscored load as released by next week', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $free = forecastFor($user);
    Season::query()->where('user_id', $user->id)->sole()->update(['increases_held' => true]);

    expect(array_slice(forecastFor($user), 1))->toBe(array_slice($free, 1));
});

it('tells whether a moved race lets the longest run reach a distance, as the whole forecast for that date does', function (float $km): void {
    $user = forecastAthlete(array_fill(0, 20, 15.0), 3, 21_097, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    app()->forgetScopedInstances();
    $season = Season::query()->where('user_id', $user->id)->sole();
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();
    $reaches = app(PlanForecast::class)->reaching($user, $season, Carbon::today(), $km);

    foreach ([1, 5, 9, 14] as $weeks) {
        $moved = (clone $race)->fill(['race_date' => $race->race_date->copy()->addWeeks($weeks)]);
        app()->forgetScopedInstances();
        $longestKm = nonNull(app(PlanForecast::class)->following($user, $season, Carbon::today(), $moved))['longest_run_km'];

        expect($reaches($moved))->toBe($longestKm >= $km);
    }
})->with([11.0, 15.0, 21.0]);

it('writes nothing, reads little, and leaves the season as it stands', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $season = Season::query()->where('user_id', $user->id)->sole();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    app()->forgetScopedInstances();

    app(PlanForecast::class)->following($user, $season, Carbon::today());

    expect(array_filter($queries, fn (string $sql): bool => ! str_starts_with($sql, 'select')))->toBe([])
        ->and(count($queries))->toBeLessThanOrEqual(30)
        ->and($season->isDirty())->toBeFalse();
});

it('forecasts nothing before there is a plan', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, null, null);
    $season = Season::factory()->for($user)->create(['starts_at' => Carbon::today(), 'ends_at' => Carbon::today()->addWeeks(12)]);

    expect(app(PlanForecast::class)->following($user, $season, Carbon::today()))->toBeNull();
});

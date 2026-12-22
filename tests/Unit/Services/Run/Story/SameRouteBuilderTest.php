<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Story\SameRouteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/** @param  array<string, mixed>  $overrides */
function routeVisit(User $user, string $date, int $paceSec, array $overrides = []): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $date.' 06:00:00',
        'distance' => 5_000,
        'elapsed_time' => $paceSec * 5,
        'average_heartrate' => 150,
        'total_elevation_gain' => 20,
        'weather_temp_c' => 26,
        ...$overrides,
    ]);

    return $activity;
}

function onRoute(Activity $current, Activity ...$earlier): void
{
    foreach ($earlier as $run) {
        DB::table('route_matches')->insert(['activity_id' => $current->id, 'earlier_activity_id' => $run->id]);
    }
}

it('shows nothing for a run whose route is new', function (): void {
    expect(app(SameRouteBuilder::class)->build(routeVisit(User::factory()->create(), '2026-03-15', 420)))->toBeNull();
});

it('picks the first, the fastest and the latest earlier run', function (): void {
    $user = User::factory()->create();
    $first = routeVisit($user, '2026-01-01', 440);
    $slower = routeVisit($user, '2026-01-10', 445);
    $best = routeVisit($user, '2026-02-01', 400, ['average_heartrate' => null]);
    $latest = routeVisit($user, '2026-03-10', 430);
    $current = routeVisit($user, '2026-03-15', 420);
    onRoute($current, $first, $slower, $best, $latest);

    expect(app(SameRouteBuilder::class)->build($current))->toBe(['visit' => 5, 'runs' => [
        ['roles' => ['first'], 'activity_id' => $first->id, 'date' => '2026-01-01', 'pace_sec_per_km' => 440.0, 'average_heartrate' => 150.0],
        ['roles' => ['best'], 'activity_id' => $best->id, 'date' => '2026-02-01', 'pace_sec_per_km' => 400.0, 'average_heartrate' => null],
        ['roles' => ['latest'], 'activity_id' => $latest->id, 'date' => '2026-03-10', 'pace_sec_per_km' => 430.0, 'average_heartrate' => 150.0],
    ]]);
});

it('names one run once when it fills more than one role', function (): void {
    $user = User::factory()->create();
    $only = routeVisit($user, '2026-03-10', 430);
    $current = routeVisit($user, '2026-03-15', 420);
    onRoute($current, $only);

    $route = nonNull(app(SameRouteBuilder::class)->build($current));

    expect($route['visit'])->toBe(2)
        ->and($route['runs'])->toHaveCount(1)
        ->and(data_get($route, 'runs.0.roles'))->toBe(['first', 'best', 'latest']);
});

it('counts every visit but compares only runs of the same kind', function (array $unfair): void {
    $user = User::factory()->create();
    /** @var array<string, mixed> $unfair */
    $other = routeVisit($user, '2026-02-01', 430, $unfair);
    $fair = routeVisit($user, '2026-03-10', 430);
    $current = routeVisit($user, '2026-03-15', 420);
    onRoute($current, $other, $fair);

    $route = nonNull(app(SameRouteBuilder::class)->build($current));

    expect($route['visit'])->toBe(3)
        ->and(array_column($route['runs'], 'activity_id'))->toBe([$fair->id]);
})->with([
    'a faster pace band' => [['elapsed_time' => 1_700]],
    'a much hotter day' => [['weather_temp_c' => 32]],
    'far more climbing' => [['total_elevation_gain' => 200]],
]);

it('does not compare two runs planned as different sessions', function (): void {
    $user = User::factory()->create();
    $past = routeVisit($user, '2026-03-10', 430);
    $current = routeVisit($user, '2026-03-15', 420);
    onRoute($current, $past);
    PlannedSession::factory()->for($user)->create(['date' => '2026-03-10', 'session_type' => SessionType::Tempo]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-03-15', 'session_type' => SessionType::Easy]);

    expect(app(SameRouteBuilder::class)->build($current))->toBeNull();
});

it('reads no other athlete\'s run even through a stray match', function (): void {
    $current = routeVisit(User::factory()->create(), '2026-03-15', 420);
    onRoute($current, routeVisit(User::factory()->create(), '2026-03-10', 430));

    expect(app(SameRouteBuilder::class)->build($current))->toBeNull();
});

<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Plan\RaceOutcomeMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function raceOutcomeMatcher(): RaceOutcomeMatcher
{
    return app(RaceOutcomeMatcher::class);
}

function outcomeMatcherRace(User $user): RaceGoal
{
    return RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-04', 'distance_m' => 10_000]);
}

function runOn(User $user, string $startsAt, float $distance, int $elapsed = 3_000): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => $startsAt, 'distance' => $distance, 'elapsed_time' => $elapsed, 'moving_time' => $elapsed]);

    return $activity;
}

it('suggests the owned race-day run closest to the race distance', function (): void {
    $user = User::factory()->create();
    $race = outcomeMatcherRace($user);
    runOn($user, '2026-10-04 06:00:00', 9_300.0);
    $closest = runOn($user, '2026-10-04 07:00:00', 10_040.0);
    runOn($user, '2026-10-04 18:00:00', 10_900.0);

    expect(nonNull(raceOutcomeMatcher()->candidates($race)->first())['activity_id'])->toBe($closest->id)
        ->and(raceOutcomeMatcher()->candidates($race))->toHaveCount(3);
});

it('breaks a distance tie with the longer run', function (): void {
    $user = User::factory()->create();
    $race = outcomeMatcherRace($user);
    runOn($user, '2026-10-04 06:00:00', 9_800.0);
    $longer = runOn($user, '2026-10-04 08:00:00', 10_200.0);

    expect(nonNull(raceOutcomeMatcher()->candidates($race)->first())['activity_id'])->toBe($longer->id);
});

it('offers nothing for a warm-up, another day, another athlete or an unfinished ingest', function (): void {
    $user = User::factory()->create();
    $race = outcomeMatcherRace($user);
    runOn($user, '2026-10-04 05:30:00', 2_000.0);
    runOn($user, '2026-10-03 07:00:00', 10_000.0);
    runOn($user, '2026-10-05 07:00:00', 10_000.0);
    runOn(User::factory()->create(), '2026-10-04 07:00:00', 10_000.0);
    $stub = Activity::factory()->for($user)->create(['analyzed_at' => null]);
    ActivityDetail::factory()->for($stub)->create(['start_date_local' => '2026-10-04 07:00:00', 'distance' => 10_000.0]);

    expect(raceOutcomeMatcher()->candidates($race)->first())->toBeNull();
});

it('shapes a candidate with the figures the athlete confirms', function (): void {
    $user = User::factory()->create();
    $race = outcomeMatcherRace($user);
    $run = runOn($user, '2026-10-04 07:00:00', 10_040.0, 2_950);

    expect(raceOutcomeMatcher()->candidates($race)->first())->toBe([
        'activity_id' => $run->id,
        'name' => nonNull($run->detail)->name,
        'distance_m' => 10_040.0,
        'elapsed_time_sec' => 2_950,
        'started_at' => '2026-10-04 07:00:00',
    ]);
});

it('counts a race as run only once its day has come and a run matches it', function (string $raceDate, float $distance, bool $ran): void {
    Carbon::setTestNow('2026-10-04 18:00:00');
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => 10_000]);
    runOn($user, '2026-10-04 07:00:00', $distance);

    expect(raceOutcomeMatcher()->wasRun($race))->toBe($ran);
    Carbon::setTestNow();
})->with([
    'a matching run on race day' => ['2026-10-04', 10_040.0, true],
    'a clearly shorter run' => ['2026-10-04', 8_900.0, false],
    'a race still ahead' => ['2026-10-05', 10_040.0, false],
]);

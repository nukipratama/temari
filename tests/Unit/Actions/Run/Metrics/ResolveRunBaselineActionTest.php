<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use App\Actions\Run\Metrics\ResolveRunBaselineAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function baselineRun(User $user, Carbon $when, float $distance, int $movingTime, ?float $hr, ?float $decoupling, ?float $trimp = null): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $when,
        'distance' => $distance,
        'moving_time' => $movingTime,
        'elapsed_time' => $movingTime,
        'average_heartrate' => $hr,
        'trimp_edwards' => $trimp,
        'stream_summary' => $decoupling === null ? null : [
            'decoupling_pct' => $decoupling,
            'drift_metric_version' => 2,
            'steady_effort_decoupling_pct' => $decoupling,
        ],
    ]);

    return $activity;
}

$asOf = fn (): Carbon => Carbon::parse('2026-06-15 08:00:00');

it('returns null when there are no prior runs in the window', function () use ($asOf): void {
    $user = User::factory()->create();

    expect(new ResolveRunBaselineAction()($user->id, $asOf()))->toBeNull();
});

it('aggregates distance-weighted pace, mean HR, and mean decoupling over the window', function () use ($asOf): void {
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(10), 10000.0, 3600, 150.0, 6.0);
    baselineRun($user, $asOf()->copy()->subDays(20), 5000.0, 1500, 160.0, 8.0);

    expect(new ResolveRunBaselineAction()($user->id, $asOf()))->toMatchArray([
        'runs' => 2,
        'avg_pace_sec_per_km' => 340, // (3600 + 1500) / 15 km
        'avg_hr' => 155,
        'avg_decoupling_pct' => 7.0,
    ]);
});

it('averages TRIMP over runs that have one and counts them', function () use ($asOf): void {
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(5), 5000.0, 1500, 150.0, 6.0, 120.0);
    baselineRun($user, $asOf()->copy()->subDays(10), 8000.0, 2400, 155.0, 7.0, 160.0);
    baselineRun($user, $asOf()->copy()->subDays(15), 3000.0, 900, null, null); // no TRIMP

    $result = nonNull(new ResolveRunBaselineAction()($user->id, $asOf()));

    expect($result['runs'])->toBe(3)
        ->and($result['avg_trimp'])->toBe(140) // (120 + 160) / 2
        ->and($result['trimp_runs'])->toBe(2);
});

it('counts the runs behind the HR average, leaving out runs with no HR', function () use ($asOf): void {
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(5), 5000.0, 1500, 150.0, null);
    baselineRun($user, $asOf()->copy()->subDays(10), 5000.0, 1500, 156.0, null);
    baselineRun($user, $asOf()->copy()->subDays(15), 5000.0, 1500, null, null);

    $result = nonNull(new ResolveRunBaselineAction()($user->id, $asOf()));

    expect($result['runs'])->toBe(3)
        ->and($result['avg_hr'])->toBe(153)
        ->and($result['hr_runs'])->toBe(2);
});

it('nulls avg_trimp and zeroes trimp_runs when no run carries a TRIMP', function () use ($asOf): void {
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(5), 5000.0, 1500, 150.0, 6.0);

    $result = nonNull(new ResolveRunBaselineAction()($user->id, $asOf()));

    expect($result['avg_trimp'])->toBeNull()
        ->and($result['trimp_runs'])->toBe(0);
});

it('excludes the current activity and runs outside the 28-day window', function () use ($asOf): void {
    $user = User::factory()->create();
    $current = baselineRun($user, $asOf()->copy()->subDay(), 8000.0, 2400, 158.0, 5.0); // dropped by exclude id
    baselineRun($user, $asOf()->copy()->subDays(40), 12000.0, 4800, 145.0, 4.0);        // out of window
    baselineRun($user, $asOf()->copy()->subDays(3), 6000.0, 1800, 150.0, 6.0);          // the only one that counts

    $result = nonNull(new ResolveRunBaselineAction()($user->id, $asOf(), $current->id));

    expect($result['runs'])->toBe(1)
        ->and($result['avg_pace_sec_per_km'])->toBe(300) // 1800 / 6 km
        ->and($result['avg_hr'])->toBe(150);
});

it('counts runs but nulls metrics that have no data', function () use ($asOf): void {
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(5), 5000.0, 1500, null, null);

    $result = nonNull(new ResolveRunBaselineAction()($user->id, $asOf()));

    expect($result['runs'])->toBe(1)
        ->and($result['avg_pace_sec_per_km'])->toBe(300)
        ->and($result['avg_hr'])->toBeNull()
        ->and($result['avg_decoupling_pct'])->toBeNull();
});

it('does not use versionless whole-run decoupling in a new baseline', function () use ($asOf): void {
    $user = User::factory()->create();
    $activity = baselineRun($user, $asOf()->copy()->subDays(5), 5000.0, 1500, 150.0, 12.0);
    nonNull($activity->detail)->update(['stream_summary' => ['decoupling_pct' => 12.0]]);

    expect(nonNull(new ResolveRunBaselineAction()($user->id, $asOf()))['avg_decoupling_pct'])->toBeNull();
});

it('counts a run with zero moving_time toward runs but leaves pace null', function () use ($asOf): void {
    // A zero elapsed_time drops out of the pace sum but still counts toward `runs`, so pace is null rather than 0/0.
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(5), 5000.0, 0, 150.0, null);

    $result = nonNull(new ResolveRunBaselineAction()($user->id, $asOf()));

    expect($result['runs'])->toBe(1)
        ->and($result['avg_pace_sec_per_km'])->toBeNull()
        ->and($result['avg_hr'])->toBe(150);
});

it('scopes the baseline to the given user', function () use ($asOf): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    baselineRun($other, $asOf()->copy()->subDays(5), 9000.0, 2700, 152.0, 5.0);

    expect(new ResolveRunBaselineAction()($user->id, $asOf()))->toBeNull();
});

// ── The per-instance memo ────────────────────────────────────────────
//
// The run-insight toolbox asks for the same baseline twice, once through
// RelativeEffort and once through RecentBaselineTool, and each scan reads
// stream_summary for every run in the 28-day window. The binding is scoped()
// so both reach the same instance and the second call is free.

it('reads the window once for repeated identical questions', function () use ($asOf): void {
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(3), 5000.0, 1500, 150.0, 4.0);

    $baseline = new ResolveRunBaselineAction();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $first = ($baseline)($user->id, $asOf());
    $second = ($baseline)($user->id, $asOf());

    expect($second)->toBe($first)
        ->and($queries)->toBe(1);
});

// The memo key must carry excludeActivityId, or a run gets measured against a
// baseline that includes itself the moment something asked without the exclusion
// first. That would be silent: the numbers stay plausible, just wrong.
it('keeps answers apart when only the excluded activity differs', function () use ($asOf): void {
    $user = User::factory()->create();
    $own = baselineRun($user, $asOf()->copy()->subDays(1), 10000.0, 6000, 120.0, null);
    baselineRun($user, $asOf()->copy()->subDays(3), 5000.0, 1500, 150.0, null);

    $baseline = new ResolveRunBaselineAction();

    $includingSelf = nonNull(($baseline)($user->id, $asOf()));
    $excludingSelf = nonNull(($baseline)($user->id, $asOf(), $own->id));

    expect($includingSelf['runs'])->toBe(2)
        ->and($excludingSelf['runs'])->toBe(1);
});

it('keeps answers apart when only the as-of moment differs', function () use ($asOf): void {
    $user = User::factory()->create();
    baselineRun($user, $asOf()->copy()->subDays(3), 5000.0, 1500, 150.0, null);

    $baseline = new ResolveRunBaselineAction();

    $now = nonNull(($baseline)($user->id, $asOf()));
    $longBefore = ($baseline)($user->id, $asOf()->copy()->subDays(20));

    expect($now['runs'])->toBe(1)
        ->and($longBefore)->toBeNull();
});

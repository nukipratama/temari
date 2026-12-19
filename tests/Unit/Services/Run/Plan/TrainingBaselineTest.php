<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Services\Run\Plan\SegmentGenerator;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Plan\LongRunCap;
use App\Services\Run\Plan\PhaseSchedule;
use App\Services\Run\Plan\RaceAmbitionAssessor;
use App\Services\Run\Plan\TrainingBaseline;
use App\Services\Run\Plan\SeasonSummaryBuilder;
use App\Support\Numeric;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use App\Actions\Run\Plan\ResolveSeasonAction;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Actions\Run\Plan\ResolveRecentEasyPaceAction;
use App\Actions\Run\Plan\ResolveRecentLongestRunAction;
use App\Actions\Run\Plan\ResolveTrainingPreferenceAction;

uses(RefreshDatabase::class);

/**
 * The athlete's paces are a sibling concern, so they are stubbed rather than
 * built out of PersonalRecord rows: `null` models the common case of a runner
 * with no VDOT yet, where only the race-distance band can cap the long run.
 */
function baselineWithEasyPace(?int $easySecPerKm): TrainingBaseline
{
    /** @var VdotEstimator&MockInterface $vdot */
    $vdot = Mockery::mock(VdotEstimator::class);
    $vdot->shouldReceive('estimate')->andReturn($easySecPerKm === null ? null : ['vdot' => 45.0]);
    $vdot->shouldReceive('raceTimeForVdot')->andReturnNull();

    /** @var TrainingPaceCalculator&MockInterface $paces */
    $paces = Mockery::mock(TrainingPaceCalculator::class);
    $paces->shouldReceive('fromVdotResult')->andReturn(
        $easySecPerKm === null
            ? null
            : ['easy' => $easySecPerKm, 'marathon' => 320, 'threshold' => 292, 'interval' => 268],
    );

    return new TrainingBaseline(
        $vdot,
        $paces,
        new ResolveActiveRaceAction(),
        new ResolveTrainingPreferenceAction(),
        new ResolveTrailingWeeksAction(),
        new ResolveRecentLongestRunAction(),
        new ResolveRecentEasyPaceAction(),
        new ResolveSeasonAction(),
        new RaceAmbitionAssessor($vdot),
    );
}

/** @param  list<float>  $volumesKm */
function weeksOf(User $user, array $volumesKm, int $runs = 4): void
{
    foreach ($volumesKm as $i => $km) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($i)->toDateString(),
            'runs' => $runs,
            'distance_km' => $km,
        ]);
    }
}

/** A run with no moving time: it sets the progression cap, and leaves no easy pace to floor an easy day with. */
function completedRun(User $user, float $distanceKm, Carbon $startedAt): void
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'distance' => $distanceKm * 1000,
        'moving_time' => null,
        'start_date_local' => $startedAt,
    ]);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-10 12:00:00');
});
afterEach(fn () => Carbon::setTestNow());

it('falls back to the floor of 3 sessions/week and a default volume with no history', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['sessions_per_week'])->toBe(3)
        ->and($result['weekly_volume_km'])->toBe(15.0)
        ->and($result['long_run_km'])->toBeGreaterThan(0.0)
        ->and($result['long_run_progression_cap_km'])->toBe(5.3);
});

it('clamps sessions_per_week to the trailing average, floored at 3 and capped at 6', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [40.0, 40.0, 40.0, 40.0], runs: 7);

    expect($trainingBaseline->forUser($user, Carbon::today())['sessions_per_week'])->toBe(6);
});

/**
 * The whole point of the anchor: one 44.7 km week is dropped rather than
 * allowed to set every session in the plan.
 */
it('trims the highest and lowest week out of weekly_volume_km', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [20.0, 22.0, 24.0, 25.0, 18.0, 44.7]);

    expect($trainingBaseline->forUser($user, Carbon::today())['weekly_volume_km'])->toBe(22.75);
});

it('takes the plain mean when there are too few weeks to trim', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [20.0, 30.0]);

    expect($trainingBaseline->forUser($user, Carbon::today())['weekly_volume_km'])->toBe(25.0);
});

it('trims as soon as a third week exists', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [10.0, 20.0, 90.0]);

    expect($trainingBaseline->forUser($user, Carbon::today())['weekly_volume_km'])->toBe(20.0);
});

it('still tracks a genuine ramp rather than lagging like a median', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [50.0, 45.0, 40.0, 35.0, 30.0, 25.0]);

    expect($trainingBaseline->forUser($user, Carbon::today())['weekly_volume_km'])->toBe(37.5);
});

it('reads only the trailing six weeks', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [20.0, 20.0, 20.0, 20.0, 20.0, 20.0, 200.0, 200.0]);

    expect($trainingBaseline->forUser($user, Carbon::today())['weekly_volume_km'])->toBe(20.0);
});

it('derives the long run as a share of weekly volume that rises as volume falls', function (
    float $weeklyKm,
    float $expectedLongRunKm,
): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, $weeklyKm));

    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe($expectedLongRunKm);
})->with([
    'under 30 km/wk takes 35%' => [20.0, 7.0],
    '30-60 km/wk takes 30%' => [45.0, 13.5],
    'over 60 km/wk takes 25%' => [70.0, 17.5],
]);

it('caps the long run by race distance, the ratio inverting as the race lengthens', function (
    int $raceDistanceM,
    float $expectedCapKm,
): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 200.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => $raceDistanceM]);

    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe($expectedCapKm);
})->with([
    '5K' => [5_000, 16.0],
    '10K' => [10_000, 20.0],
    'half' => [21_097, 22.0],
    '25K stays half-marathon class' => [25_000, 22.0],
    'marathon' => [42_195, 35.0],
]);

it('floors the long run so the arc reaches its readiness distance at its own peak', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 26.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2026-10-03']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 26.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-10-03',
    ]);

    // The share alone gives 26.0 x 0.35 = 9.1 km, and this eight-week arc
    // only ever ramps to 1.075. A 10K's readiness long run is 12 km, well
    // under the 20 km race band, so the floor lifts the baseline
    // to 12 / 1.075 = 11.2 and the ramp carries it to 12 at the peak.
    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(11.2);
});

it('stages the long-run climb when a race block starts above recent capacity', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 26.0));
    completedRun($user, 8.0, Carbon::today()->subDays(12));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2026-10-03']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 26.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-10-03',
    ]);

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['weekly_volume_km'])->toBe(26.0)
        ->and($result['long_run_km'])->toBe(11.2)
        ->and($result['long_run_cap_km']->longKm)->toBe(13.0)
        ->and($result['long_run_progression_cap_km'])->toBe(8.8);

    foreach ([1.0, 1.2, 1.4] as $multiplier) {
        expect(SegmentGenerator::coreKmFor(
            SessionType::Long,
            1,
            $result['long_run_km'],
            $multiplier,
            $result['long_run_cap_km'],
            longRunProgressionCapKm: $result['long_run_progression_cap_km'],
        ))->toBeLessThanOrEqual(8.8);
    }

    expect(SegmentGenerator::coreKmFor(
        SessionType::Tempo,
        1,
        $result['long_run_km'],
        1.0,
        $result['long_run_cap_km'],
        longRunProgressionCapKm: $result['long_run_progression_cap_km'],
    ))->toBe(7.3);
});

it('does not jump toward a race floor when only a taper remains', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 26.0));
    completedRun($user, 5.0, Carbon::today()->subDays(6));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2026-08-16']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 26.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-08-16',
    ]);

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['long_run_km'])->toBe(9.1)
        ->and($result['long_run_progression_cap_km'])->toBe(5.5);
});

it('ignores runs older than the recent-capacity window', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 40.0));
    completedRun($user, 5.0, Carbon::today()->subDays(31));

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['long_run_km'])->toBe(12.0)
        ->and($result['long_run_cap_km'])->toEqual(new LongRunCap(22.0))
        ->and($result['long_run_progression_cap_km'])->toBe(5.3);
});

it('keeps the minimum viable long run with only a very short recent run', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    completedRun($user, 2.0, Carbon::today()->subDays(4));

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['weekly_volume_km'])->toBe(15.0)
        ->and($result['long_run_km'])->toBe(5.3)
        ->and($result['long_run_progression_cap_km'])->toBe(3.0);
});

it('lets existing safeguards bind when a recent outlier is higher', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 40.0));
    completedRun($user, 50.0, Carbon::today()->subDays(7));

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['weekly_volume_km'])->toBe(40.0)
        ->and($result['long_run_km'])->toBe(12.0)
        ->and($result['long_run_cap_km'])->toEqual(new LongRunCap(22.0))
        ->and($result['long_run_progression_cap_km'])->toBe(55.0);
});

it('leaves an ordinary long-run prescription unchanged when recent capacity already covers it', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 26.0));
    completedRun($user, 12.0, Carbon::today()->subDays(8));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2026-10-03']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 26.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-10-03',
    ]);

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['long_run_km'])->toBe(11.2)
        ->and($result['long_run_progression_cap_km'])->toBe(13.2);
});

it('sizes the race floor off the block ramp alone, not the general weeks before it', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 40.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 21_097, 'race_date' => '2027-03-08']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 40.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2027-03-08',
    ]);

    // The half's 16-week block peaks at 1.075^4, so 21.1 km / 1.3355 rounds up to 15.8.
    // Ramping the general weeks too would reach the 1.4 cap and floor at 15.1.
    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(15.8);
});

it('floors a marathon at its readiness distance rather than the race distance', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 26.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 42_195, 'race_date' => '2026-10-03']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 26.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-10-03',
    ]);

    // This block only tapers past a Build week at 1.0, so the baseline is the 30 km readiness itself, never 42 km.
    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(30.0);
});

it('lets the race target pass what the level asks for, and keeps the other days at that level', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 12.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2026-10-05']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 12.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-10-05',
    ]);

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['long_run_km'])->toBe(11.2)
        ->and($result['long_run_cap_km'])->toEqual(new LongRunCap(12.0, 6.0, 6.0));
});

it('applies no race-distance floor without a season to place the week in', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 26.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2026-10-05']);

    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(9.1);
});

it('falls back to the half-marathon cap when no race is set', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 200.0));

    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(22.0);
});

it('caps the long run at 2.5 hours of easy running when a VDOT exists', function (): void {
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 200.0));

    // 7:30/km easy → 150 min buys 20 km, tighter than the 22 km no-race band.
    expect(baselineWithEasyPace(450)->forUser($user, Carbon::today())['long_run_km'])->toBe(20.0);
});

it('lets the race band bind when it is tighter than the time cap', function (): void {
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 200.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 5_000]);

    // 5:00/km easy buys 30 km on time, so the 5K band decides instead.
    expect(baselineWithEasyPace(300)->forUser($user, Carbon::today())['long_run_km'])->toBe(16.0);
});

it('skips the time cap entirely for an athlete with no VDOT', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 40.0));

    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(12.0);
});

it('never prescribes a long run below the floor', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 5.0));

    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(3.0);
});

/**
 * The reported regression: a runner averaging ~22 km/week was prescribed a
 * 24 km long run — a one-off event — which scaled the whole week to ~59 km.
 */
it('anchors a real 22 km/week runner near 8 km, not on their one-off 24 km run', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [20.0, 22.0, 24.0, 25.0, 18.0, 44.7]);
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000]);

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['weekly_volume_km'])->toBe(22.75)
        ->and($result['long_run_km'])->toBe(8.0);
});

it('an explicit sessions_per_week preference overrides the behavioral average and floor of 3', function (bool $withHistory): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    if ($withHistory) {
        weeksOf($user, [40.0], runs: 6);
    }
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 2]);

    expect($trainingBaseline->forUser($user, Carbon::today())['sessions_per_week'])->toBe(2);
})->with([
    'with history' => true,
    'with zero history' => false,
]);

it('seeds cold-start defaults from experience_level with zero history', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    TrainingPreference::factory()->for($user)->create([
        'experience_level' => ExperienceLevel::NewToRunning,
        'sessions_per_week' => null,
    ]);

    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['sessions_per_week'])->toBe(3)
        ->and($result['weekly_volume_km'])->toBe(8.0);
});

it('seeds an experienced athlete conservatively rather than on their say-so', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    TrainingPreference::factory()->for($user)->create([
        'experience_level' => ExperienceLevel::Experienced,
        'sessions_per_week' => null,
    ]);

    expect($trainingBaseline->forUser($user, Carbon::today())['weekly_volume_km'])->toBe(22.0);
});

it('real logged behavior wins over an experience_level seed once any history exists', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    TrainingPreference::factory()->for($user)->create([
        'experience_level' => ExperienceLevel::Experienced,
        'sessions_per_week' => null,
    ]);
    weeksOf($user, [22.0]);

    expect($trainingBaseline->forUser($user, Carbon::today())['weekly_volume_km'])->toBe(22.0);
});

/**
 * The floor divides race distance by the biggest multiplier the arc reaches,
 * to land the long run ON the race distance at the arc's own peak. A taper
 * multiplier is a REDUCTION, so dividing by it inflated the baseline instead:
 * an all-taper arc divided 10 km by its own taper figure and floored a 20
 * km/week athlete at half their week, above what a full arc with a real ramp
 * asks of them. Less runway must never buy a bigger long run.
 */
it('prescribes less for a race one week out than for one twelve weeks out', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $withRaceOn = function (string $raceDate) use ($trainingBaseline): float {
        $user = User::factory()->create();
        weeksOf($user, array_fill(0, 6, 20.0));
        RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => $raceDate]);
        Season::factory()->for($user)->create([
            'anchor_weekly_volume_km' => 20.0,
            'starts_at' => '2026-08-10',
            'ends_at' => $raceDate,
        ]);

        return $trainingBaseline->forUser($user, Carbon::today())['long_run_km'];
    };

    expect($withRaceOn('2026-08-16'))->toBeLessThan($withRaceOn('2026-11-01'));
});

it('applies no race-distance floor on a taper-only arc with nothing to ramp', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 26.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2026-08-16']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 26.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-08-16',
    ]);

    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(9.1);
});

/**
 * The long-run ceilings were applied to the baseline and the volume
 * multiplier applied after, so the ramp walked straight through them: a
 * 52-week-out 10K prescribed a 31.1 km long run and a 20.2 km tempo.
 */
it('never prescribes a long run past the race band however long the arc is', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 60.0));
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => '2027-08-09']);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 60.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2027-08-09',
    ]);

    $baselineData = $trainingBaseline->forUser($user, Carbon::today());
    $phases = array_map(
        fn (array $week): PlanPhase => $week['phase'],
        PhaseSchedule::forRace(Carbon::parse('2026-08-10'), Carbon::parse('2027-08-09'), 10_000.0),
    );

    foreach (PhaseSchedule::volumeMultipliers($phases) as $multiplier) {
        expect(SegmentGenerator::coreKmFor(
            SessionType::Long,
            1,
            $baselineData['long_run_km'],
            $multiplier,
            $baselineData['long_run_cap_km'],
        ))->toBeLessThanOrEqual(20.0);
    }
});

it('reports self_scaled true with no active race and false with one', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $withoutRace = User::factory()->create();
    $withRace = User::factory()->create();
    RaceGoal::factory()->for($withRace)->create(['distance_m' => 10_000, 'race_date' => '2027-08-09']);

    expect($trainingBaseline->forUser($withoutRace, Carbon::today())['self_scaled'])->toBeTrue()
        ->and($trainingBaseline->forUser($withRace, Carbon::today())['self_scaled'])->toBeFalse();
});

function blockMeanKm(User $user, Season $season): float
{
    $block = array_filter(
        app(SeasonSummaryBuilder::class)->plannedWeeks($user, $season->refresh()),
        fn (array $week): bool => $week['zone'] === PhaseSchedule::ZONE_BLOCK,
    );

    return array_sum(array_column($block, 'planned_km')) / count($block);
}

function flooredRaceSeason(User $user, float $anchorKm, ?float $floorKm, string $raceDate = '2026-11-01'): Season
{
    weeksOf($user, array_fill(0, 6, $anchorKm));
    completedRun($user, 14.0, Carbon::today()->subDays(3));
    $race = RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'race_date' => $raceDate]);

    return Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'anchor_weekly_volume_km' => $anchorKm,
        'volume_floor_km' => $floorKm,
        'starts_at' => '2026-08-10',
        'ends_at' => $raceDate,
    ]);
}

/**
 * The audit case: a 24.4 km anchor under a 25.91 km twelve-week mean planned
 * a block averaging 22.05 km.
 */
it('lifts the long run until the race block averages the season\'s volume floor', function (): void {
    $user = User::factory()->create();
    $season = flooredRaceSeason($user, 20.0, 27.0);

    $mean = blockMeanKm($user, $season);

    expect($mean)->toBeGreaterThanOrEqual(27.0)
        ->and($mean)->toBeLessThan(27.5);
});

it('leaves the long run to the share and the readiness distance when the season has no floor', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    flooredRaceSeason($user, 20.0, null);

    // The twelve-week block peaks at 1.075^2: 12 / 1.155625 rounds up to 10.4.
    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(10.4);
});

it('sizes the other days from the floor when the floor asks for the bigger week', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    flooredRaceSeason($user, 20.0, 27.0);
    $result = $trainingBaseline->forUser($user, Carbon::today());

    expect($result['long_run_cap_km']->otherDaysCapKm)->toBe(13.5);
});

it('never takes the long run past the race target to fill the volume floor', function (): void {
    $user = User::factory()->create();
    flooredRaceSeason($user, 26.0, 26.0);
    completedRun($user, 30.0, Carbon::today()->subDays(4));
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 2, 'run_days' => null, 'long_run_day' => null]);
    $result = baselineWithEasyPace(null)->forUser($user, Carbon::today());

    expect($result['long_run_cap_km']->otherDaysBaselineKm)->toBe(13.0)
        ->and($result['long_run_km'])->toBe(13.0);
});

it('averages the last twelve logged weeks, plainly, for the floor', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, [...array_fill(0, 11, 20.0), 44.0, 90.0]);

    expect($trainingBaseline->recentWeeklyMeanKm($user, Carbon::today()))->toBe(22.0)
        ->and($trainingBaseline->recentWeeklyMeanKm(User::factory()->create(), Carbon::today()))->toBeNull();
});

it('averages the floor over its training weeks, none more than 10% above it, while its increases are held', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $held = User::factory()->create();
    flooredRaceSeason($held, 20.0, 27.0)->update(['increases_held' => true]);
    $released = User::factory()->create();
    flooredRaceSeason($released, 20.0, 27.0);

    $weeks = app(SeasonSummaryBuilder::class)->plannedWeeks($held, Season::query()->where('user_id', $held->id)->firstOrFail());
    $trainingWeeksKm = array_column(array_filter($weeks, fn (array $week): bool => ! in_array($week['phase'], [PlanPhase::Deload, PlanPhase::Taper], true)), 'planned_km');

    expect(array_sum($trainingWeeksKm) / count($trainingWeeksKm))->toBeGreaterThanOrEqual(27.0)
        ->and(collect($trainingWeeksKm)->max())->toBeLessThanOrEqual(27.0 * 1.10)
        ->and($trainingBaseline->forUser($held, Carbon::today())['long_run_km'])
        ->toBeLessThan($trainingBaseline->forUser($released, Carbon::today())['long_run_km']);
});

it('drops the readiness climb while a floorless block\'s increases are held', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    flooredRaceSeason($user, 20.0, null)->update(['increases_held' => true]);

    // 20 x 0.35 = 7.0 km, with neither the 12 km readiness target nor the 10 km race distance lifting it.
    expect($trainingBaseline->forUser($user, Carbon::today())['long_run_km'])->toBe(7.0);
});

/** @return array<mixed> */
function trainingBaselineMemo(TrainingBaseline $baseline, string $property): array
{
    return arrayOf(new ReflectionProperty(TrainingBaseline::class, $property)->getValue($baseline));
}

/** @param  array<mixed>  $block */
function volumeFloorKmFor(TrainingBaseline $baseline, RaceGoal $race, array $block, Season $season, int $sessionsPerWeek, float $longRunCapKm = INF, float $progressionCapKm = INF): float
{
    $method = new ReflectionMethod(TrainingBaseline::class, 'volumeFloorKm');

    return Numeric::float($method->invoke($baseline, $race, $block, $season, $sessionsPerWeek, $longRunCapKm, $progressionCapKm, ['projected_race_seconds' => null, 'fall_off_tilt' => null, 'run_days' => null, 'long_run_day' => null, 'two_run_quality_eligible' => false]));
}

it('never solves the floor past what the session ceilings let the block reach', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    $season = flooredRaceSeason($user, 20.0, 27.0);
    $race = RaceGoal::query()->where('user_id', $user->id)->firstOrFail();
    $block = arrayOf(new ReflectionMethod(TrainingBaseline::class, 'block')->invoke($trainingBaseline, $race, $season));
    $floorFor = function (float $floorKm, float $progressionCapKm) use ($trainingBaseline, $race, $block, $season): float {
        $season->volume_floor_km = $floorKm;

        return volumeFloorKmFor($trainingBaseline, $race, $block, $season, 4, INF, $progressionCapKm);
    };

    expect($floorFor(27.0, 3.0))->toBe($floorFor(50.0, 3.0))
        ->and($floorFor(27.0, 3.0))->toBeLessThan($floorFor(50.0, INF))
        ->and($floorFor(27.0, INF))->toBeLessThan($floorFor(50.0, INF));
});

it('solves a capped floor to the smallest tenth that reaches it', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    $season = flooredRaceSeason($user, 20.0, 27.0);
    $race = RaceGoal::query()->where('user_id', $user->id)->firstOrFail();
    $block = arrayOf(new ReflectionMethod(TrainingBaseline::class, 'block')->invoke($trainingBaseline, $race, $season));
    $floorFor = function (float $floorKm) use ($trainingBaseline, $race, $block, $season): float {
        $season->volume_floor_km = $floorKm;

        return volumeFloorKmFor($trainingBaseline, $race, $block, $season, 4, INF, 6.0);
    };

    expect($floorFor(17.4))->toBe(7.3)
        ->and($floorFor(22.14))->toBe(12.0);
});

it('does not rebuild the race block on a second forUser() call in the same scope', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    flooredRaceSeason($user, 20.0, 27.0);

    $trainingBaseline->forUser($user, Carbon::today());
    $solves = trainingBaselineMemo($trainingBaseline, 'volumeFloorMemo');
    $trainingBaseline->forUser($user, Carbon::today());

    expect(trainingBaselineMemo($trainingBaseline, 'blockMemo'))->toHaveCount(1)
        ->and($solves)->toHaveCount(1)
        ->and(trainingBaselineMemo($trainingBaseline, 'volumeFloorMemo'))->toBe($solves);
});

it('recomputes the block and floor when a key input changes', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    $season = flooredRaceSeason($user, 20.0, 27.0);
    $race = RaceGoal::query()->where('user_id', $user->id)->firstOrFail();

    $blockMethod = new ReflectionMethod(TrainingBaseline::class, 'block');
    $block = arrayOf($blockMethod->invoke($trainingBaseline, $race, $season));

    $first = volumeFloorKmFor($trainingBaseline, $race, $block, $season, 4);
    $repeat = volumeFloorKmFor($trainingBaseline, $race, $block, $season, 4);

    expect($repeat)->toBe($first)
        ->and(trainingBaselineMemo($trainingBaseline, 'blockMemo'))->toHaveCount(1)
        ->and(trainingBaselineMemo($trainingBaseline, 'volumeFloorMemo'))->toHaveCount(1);

    volumeFloorKmFor($trainingBaseline, $race, $block, $season, 5);

    expect(trainingBaselineMemo($trainingBaseline, 'volumeFloorMemo'))->toHaveCount(2);
});

it('sizes a self-scaled cycle so its four weeks average the anchor unless a long-run cap binds', function (float $anchorKm, int $sessions): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, $anchorKm), $sessions);
    completedRun($user, $anchorKm * 0.45, Carbon::today()->subDays(5));
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => $sessions, 'run_days' => null, 'long_run_day' => null]);
    $season = Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => $anchorKm,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-09-06',
    ]);

    $plannedKm = array_column(app(SeasonSummaryBuilder::class)->plannedWeeks($user, $season), 'planned_km');
    $meanKm = array_sum($plannedKm) / count($plannedKm);
    $baseline = $trainingBaseline->forUser($user, Carbon::today());

    if ($baseline['long_run_km'] < $baseline['long_run_cap_km']->longKm) {
        expect($meanKm)->toBeGreaterThanOrEqual($anchorKm * 0.95)->toBeLessThanOrEqual($anchorKm * 1.05);
    } else {
        expect($meanKm)->toBeLessThan($anchorKm * 1.05);
    }
})->with([20.0, 70.0])->with([2, 3, 4, 5, 6]);

it('lets a long-run cap hold a self-scaled cycle under its anchor', function (float $anchorKm, int $sessions): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, $anchorKm), $sessions);
    completedRun($user, $anchorKm * 0.45, Carbon::today()->subDays(5));
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => $sessions, 'run_days' => null, 'long_run_day' => null]);
    Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => $anchorKm,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-09-06',
    ]);

    $baseline = $trainingBaseline->forUser($user, Carbon::today());

    expect($baseline['long_run_km'])->toBe($baseline['long_run_cap_km']->longKm);
})->with([
    'two sessions at 20 km' => [20.0, 2],
    'two sessions at 40 km' => [40.0, 2],
    'four sessions at 70 km' => [70.0, 4],
]);

it('lets the sessions under the progression cap carry a self-scaled cycle to its anchor', function (float $anchorKm, int $sessions, float $longestKm): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, $anchorKm), $sessions);
    completedRun($user, $longestKm, Carbon::today()->subDays(5));
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => $sessions, 'run_days' => null, 'long_run_day' => null]);
    $season = Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => $anchorKm,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-09-06',
    ]);

    $plannedKm = array_column(app(SeasonSummaryBuilder::class)->plannedWeeks($user, $season), 'planned_km');
    $baseline = $trainingBaseline->forUser($user, Carbon::today());

    expect(array_sum($plannedKm) / count($plannedKm))->toBeGreaterThanOrEqual($anchorKm)
        ->and($baseline['long_run_progression_cap_km'])->toBe(round($longestKm * 1.1, 1));
})->with([
    'four sessions at 20 km, 7 km longest' => [20.0, 4, 7.0],
    'four sessions at 30 km, 10.5 km longest' => [30.0, 4, 10.5],
    'five sessions at 40 km, 8 km longest' => [40.0, 5, 8.0],
]);

it('takes a self-scaled cycle as near its anchor as the progression cap allows when the anchor is out of reach', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 30.0), 4);
    completedRun($user, 5.0, Carbon::today()->subDays(5));
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 4]);
    $season = Season::factory()->for($user)->create([
        'anchor_weekly_volume_km' => 30.0,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-09-06',
    ]);

    $plannedKm = array_column(app(SeasonSummaryBuilder::class)->plannedWeeks($user, $season), 'planned_km');
    $baseline = $trainingBaseline->forUser($user, Carbon::today());

    expect($baseline['long_run_km'])->toBeGreaterThan($baseline['long_run_progression_cap_km'])
        ->and(array_sum($plannedKm) / count($plannedKm))->toBeLessThan(30.0);
});

it('caps the long run for a race beyond the marathon at the general aerobic ceiling, not the marathon one', function (): void {
    $trainingBaseline = baselineWithEasyPace(null);
    $marathoner = User::factory()->create();
    weeksOf($marathoner, array_fill(0, 6, 90.0));
    RaceGoal::factory()->for($marathoner)->create(['distance_m' => 42_195, 'race_date' => Carbon::today()->addWeeks(10)]);
    Season::factory()->for($marathoner)->create(['anchor_weekly_volume_km' => 90.0, 'starts_at' => Carbon::today(), 'ends_at' => Carbon::today()->addWeeks(10)]);

    $ultraRunner = User::factory()->create();
    weeksOf($ultraRunner, array_fill(0, 6, 90.0));
    RaceGoal::factory()->for($ultraRunner)->create(['distance_m' => 80_000, 'race_date' => Carbon::today()->addWeeks(10)]);
    Season::factory()->for($ultraRunner)->create(['anchor_weekly_volume_km' => 90.0, 'starts_at' => Carbon::today(), 'ends_at' => Carbon::today()->addWeeks(10)]);

    expect($trainingBaseline->forUser($marathoner, Carbon::today())['long_run_cap_km']->longKm)->toBe(35.0)
        ->and($trainingBaseline->forUser($ultraRunner, Carbon::today())['long_run_cap_km']->longKm)->toBe(22.0)
        ->and($trainingBaseline->forUser($ultraRunner, Carbon::today())['long_run_cap_km']->otherDaysBaselineKm)->toBe($trainingBaseline->forUser($ultraRunner, Carbon::today())['long_run_km']);
});

function pacedRun(User $user, float $distanceKm, int $secPerKm, Carbon $startedAt): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $distanceKm * 1000,
        'moving_time' => (int) round($distanceKm * $secPerKm),
        'start_date_local' => $startedAt,
    ]);
}

it('floors an easy day at thirty minutes of the VDOT easy pace, rounded up to the tenth', function (): void {
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 20.0));
    pacedRun($user, 5.0, 300, Carbon::today()->subDays(2));

    expect(SegmentGenerator::easyFloorKm(baselineWithEasyPace(470)->forUser($user, Carbon::today())['easy_floor_km']))->toBe(3.9);
});

it('floors an easy day at thirty minutes of the recent median moving pace without a VDOT', function (): void {
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 20.0));
    pacedRun($user, 5.0, 360, Carbon::today()->subDays(2));
    pacedRun($user, 6.0, 380, Carbon::today()->subDays(5));
    pacedRun($user, 7.0, 400, Carbon::today()->subDays(9));

    expect(SegmentGenerator::easyFloorKm(baselineWithEasyPace(null)->forUser($user, Carbon::today())['easy_floor_km']))->toBe(4.8);
});

it('sets no easy floor with neither a VDOT nor a recent paced run', function (): void {
    $user = User::factory()->create();
    weeksOf($user, array_fill(0, 6, 20.0));
    completedRun($user, 8.0, Carbon::today()->subDays(2));

    expect(baselineWithEasyPace(null)->forUser($user, Carbon::today())['easy_floor_km'])->toBeNull();
});

it('reads the established level as the best six-week trimmed mean of the last 26 weeks', function (): void {
    $user = User::factory()->create();
    weeksOf($user, [6.0, 7.0, 0.0, 13.0, 7.0, 7.0, 7.0, 18.0, 20.0, 19.0, 21.0, 22.0, 19.0, 18.0, ...array_fill(0, 12, 10.0), 40.0]);

    expect(baselineWithEasyPace(null)->establishedLevelKm($user, Carbon::today()))->toBe(19.75)
        ->and(baselineWithEasyPace(null)->establishedLevelKm(User::factory()->create(), Carbon::today()))->toBeNull();
});

it('reads the established level only from a window that held it for three weeks', function (array $outlierWeeks, float $levelKm): void {
    $user = User::factory()->create();
    weeksOf($user, array_map(static fn (int $i): float => in_array($i, $outlierWeeks, true) ? 100.0 : 25.0, range(0, 19)));

    expect(baselineWithEasyPace(null)->establishedLevelKm($user, Carbon::today()))->toBe($levelKm);
})->with([
    'one outlier week' => [[8], 25.0],
    'two outlier weeks side by side' => [[8, 9], 25.0],
    'two outlier weeks apart' => [[6, 10], 25.0],
    'three weeks at the higher level' => [[8, 9, 10], 62.5],
]);

it('counts the whole weeks since the athlete last ran a given volume', function (): void {
    $user = User::factory()->create();
    weeksOf($user, [6.0, 7.0, 0.0, 13.0, 7.0, 18.0, 20.0]);

    expect(baselineWithEasyPace(null)->weeksSinceKm($user, Carbon::today(), 15.0))->toBe(5)
        ->and(baselineWithEasyPace(null)->weeksSinceKm($user, Carbon::today(), 50.0))->toBe(26);
});

it('does not let one strong week after a long low stretch end the break', function (): void {
    $user = User::factory()->create();
    weeksOf($user, [16.8, 8.5, 6.6, 7.8, 0.0, 10.0, 10.2, 10.0, 3.4, 5.0, 0.0, 5.0, 0.0, 5.0, 5.2, 18.2, 15.2, 25.7, 22.4, 18.1, 20.5, 16.4, 3.2, 10.1, 7.1, 13.4]);

    expect(baselineWithEasyPace(null)->weeksSinceKm($user, Carbon::today(), 14.85))->toBe(15);
});

it('dates the break from the last trailing mean at the volume when no single week at it had one', function (): void {
    $user = User::factory()->create();
    weeksOf($user, [8.0, 5.0, 10.0, 8.0, 40.0, 18.0, 0.0, 25.0, 0.0, 0.0]);
    $baseline = baselineWithEasyPace(null);

    expect($baseline->weeksSinceKm($user, Carbon::today(), $baseline->establishedLevelKm($user, Carbon::today()) * 0.75))->toBe(2);
});

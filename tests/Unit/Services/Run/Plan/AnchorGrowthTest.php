<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\PlannedSessionStatus;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\AnchorGrowth;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function growthRun(User $user, Carbon $day, float $km, int $secPerKm, int $overCapSec = 0): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => (int) round($km * $secPerKm),
        'elapsed_time' => (int) round($km * $secPerKm),
        'start_date_local' => $day->copy()->setTime(7, 0),
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => $overCapSec],
    ]);
}

function growthAthlete(float $weeklyKm, int $sessions = 4, float $longestKm = 14.0, int $secPerKm = 360, ?string $raceDate = null): User
{
    $user = User::factory()->create();
    foreach (range(0, 11) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subDay()->subWeeks($i)->toDateString(),
            'distance_km' => $weeklyKm,
            'runs' => $sessions,
            'form_status' => 'optimal',
        ]);
    }
    growthRun($user, Carbon::today()->subDays(2), $longestKm, $secPerKm);
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Experienced, 'sessions_per_week' => $sessions]);
    if ($raceDate !== null) {
        RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => 10_000, 'goal_time_sec' => 3_600]);
    }

    return $user;
}

/** Plans the current week, runs it at `$share` of what it asks, and moves to the next Monday. */
function growthWeek(User $user, float $share = 1.0, float $longestKm = 14.0, int $secPerKm = 360, int $overCapSec = 0): float
{
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    $rows = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', [$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()])->orderBy('date')->get();
    $baseline = app(TrainingBaseline::class)->forUser($user, $monday);
    $kmByDate = PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);
    foreach ($rows as $row) {
        $row->update(['prescribed_km' => $kmByDate[$row->date->toDateString()], 'status' => PlannedSessionStatus::Done]);
        if (TimeTrial::of($row) instanceof TimeTrial) {
            growthRun($user, $row->date, $kmByDate[$row->date->toDateString()], $secPerKm - 60);
        }
    }
    $easyDay = $rows->first(fn (PlannedSession $row): bool => $row->session_type === SessionType::Easy);
    growthRun($user, nonNull($easyDay)->date, $longestKm, $secPerKm, $overCapSec);

    $ranKm = round(array_sum($kmByDate) * $share, 2);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $monday->copy()->addDays(6)->toDateString(), 'distance_km' => $ranKm, 'runs' => 4, 'form_status' => 'optimal']);
    Carbon::setTestNow($monday->copy()->addWeek()->setTime(8, 0));
    app()->forgetScopedInstances();

    return $ranKm;
}

function growthSeason(User $user): Season
{
    app()->forgetScopedInstances();

    $season = app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    app(SeasonService::class)->growAnchor($season, $user, Carbon::today());

    return $season;
}

it('never compounds the plan on itself: an athlete who runs exactly what is asked keeps the anchor', function (?string $raceDate): void {
    $user = growthAthlete(25.0, raceDate: $raceDate);
    $opening = growthSeason($user);
    [$anchorKm, $floorKm] = [$opening->anchor_weekly_volume_km, $opening->volume_floor_km];

    foreach (range(1, 10) as $week) {
        growthWeek($user);
    }

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe($anchorKm)
        ->and(growthSeason($user)->volume_floor_km)->toBe($floorKm);
})->with(['goal-less' => [null], '10K block' => ['2026-12-13']]);

it('lifts the anchor by what the athlete held above the plan, on the third steady week and not before', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    $afterTwo = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);

    $season = growthSeason($user);

    expect($afterTwo)->toBe(25.0)
        ->and($season->anchor_weekly_volume_km)->toEqualWithDelta(28.75, 0.05)
        ->and($season->anchor_moved_on?->toDateString())->toBe('2026-10-12');
});

it('lifts a race season\'s volume floor with the anchor, so the block asks for the level held', function (): void {
    $user = growthAthlete(25.0, raceDate: '2026-12-13');
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }

    $season = growthSeason($user);

    expect($season->anchor_weekly_volume_km)->toBeGreaterThan(27.0)
        ->and($season->volume_floor_km)->toBe($season->anchor_weekly_volume_km);
});

it('grows only on a regeneration, never on an ordinary read', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    $afterRead = app(SeasonService::class)->ensureCurrent($user, Carbon::today())->anchor_weekly_volume_km;

    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect($afterRead)->toBe(25.0)
        ->and(Season::query()->where('user_id', $user->id)->sole()->anchor_weekly_volume_km)->toBeGreaterThan(28.0);
});

it('counts three new weeks before the next rise', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    $first = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    $withRecoveryWeek = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);

    expect($withRecoveryWeek)->toBe($first)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(nonNull($first) * 1.1);
});

it('ignores one big week', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user);
    growthWeek($user, 2.0);
    growthWeek($user);

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(25.0);
});

it('counts a week at 90% of the plan as steady and one below it as a break in the run', function (float $share, bool $rises): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 1.15);
    growthWeek($user, $share);
    growthWeek($user, 1.15);

    expect(growthSeason($user)->anchor_weekly_volume_km > 25.0)->toBe($rises);
})->with([[0.91, true], [0.88, false]]);

it('does not count a week whose easy running went over the heart-rate cap', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15, overCapSec: 3_600);
    growthWeek($user, 1.15);

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(25.0);
});

it('neither counts a recovery week nor lets it break the run', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 0.7);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    growthWeek($user, 0.5);
    $afterRecovery = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);

    expect(PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-10-12')->value('phase'))->toBe(PlanPhase::Deload)
        ->and($afterRecovery)->toBe(25.0)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(27.0);
});

it('lifts a low anchor to the level the thirty-minute floors already ask for, once the athlete has held it', function (): void {
    $user = growthAthlete(8.2, sessions: 3, longestKm: 5.6, secPerKm: 498, raceDate: '2026-12-13');
    growthSeason($user);
    $ranKm = [];
    foreach (range(1, 3) as $week) {
        $ranKm[] = growthWeek($user, longestKm: 5.6, secPerKm: 498);
    }

    $anchorKm = growthSeason($user)->anchor_weekly_volume_km;

    expect($ranKm[0])->toBeGreaterThan(10.0)
        ->and($anchorKm)->toBeGreaterThan(9.5)
        ->and($anchorKm)->toBeLessThanOrEqual(max($ranKm));
});

it('keeps the first training week after a rise within 20% of the level held, build ramp included', function (float $weeklyKm, float $share, ?string $raceDate): void {
    $user = growthAthlete($weeklyKm, raceDate: $raceDate);
    $openingKm = growthSeason($user)->anchor_weekly_volume_km;
    $held = [];
    foreach (range(1, 3) as $week) {
        $held[] = growthWeek($user, $share);
    }
    $season = growthSeason($user);

    expect($season->anchor_weekly_volume_km)->toBeGreaterThan(nonNull($openingKm))
        ->and(app(AnchorGrowth::class)->nextTrainingWeekKm($user, $season, Carbon::today()))->toBeLessThanOrEqual(collect($held)->median() * 1.2);
})->with([
    'goal-less' => [25.0, 1.15, null],
    'goal-less far over' => [25.0, 1.8, null],
    'block' => [25.0, 1.3, '2026-12-13'],
    'low volume block' => [14.0, 1.5, '2026-12-13'],
]);

it('grows again once a return from a break has ended', function (): void {
    $user = growthAthlete(25.0);
    $season = growthSeason($user);
    $season->update(['return_level_km' => 30.0, 'return_break_weeks' => 4, 'return_step' => 1, 'return_step_started_at' => '2026-09-14']);
    $ended = growthSeason($user);
    $endedOn = $ended->anchor_moved_on?->toDateString();
    $endedKm = $ended->anchor_weekly_volume_km;
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }

    expect($ended->return_level_km)->toBeNull()
        ->and($endedOn)->toBe('2026-09-21')
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(nonNull($endedKm) * 1.1);
});

it('still lowers the anchor when the athlete falls well short of the plan', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 6) as $week) {
        growthWeek($user, 0.5);
    }
    $season = growthSeason($user);

    expect($season->anchor_weekly_volume_km)->toBeLessThan(18.0)
        ->and($season->anchor_moved_on)->not->toBeNull();
});

it('holds the anchor while the season holds its increases, ramps back from a break or tapers', function (array $state): void {
    $user = growthAthlete(25.0, raceDate: '2026-12-13');
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    $season = Season::query()->where('user_id', $user->id)->firstOrFail();
    $today = isset($state['taper']) ? Carbon::parse('2026-12-01') : Carbon::today();
    $season->forceFill(array_diff_key($state, ['taper' => true]));

    expect(app(AnchorGrowth::class)->levelKm($user, $season, $today))->toBeNull();
})->with([
    'increases held' => [['increases_held' => true]],
    'return ramp' => [['return_level_km' => 40.0]],
    'taper' => [['taper' => true]],
    'no anchor' => [['anchor_weekly_volume_km' => null, 'volume_floor_km' => null]],
]);

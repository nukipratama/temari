<?php

declare(strict_types=1);

use App\Services\Run\Plan\TimeTrial;
use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolveSeasonAction;
use App\Enums\IngestState;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Support\Numeric;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\PhaseSchedule;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\TrainingBaseline;
use App\Enums\RaceOutcome;
use App\Enums\SeasonPerformance;
use App\Enums\SessionType;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-10 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function seasonServiceUnderTest(): SeasonService
{
    return app(SeasonService::class);
}

it('opens, keeps, peeks and auto-cycles a self-scaled 12-week season with its five goals for a user with no active race', function (): void {
    $user = User::factory()->create();

    expect(seasonServiceUnderTest()->peekCurrent($user, Carbon::today()))->toBeNull()
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(0);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->race_goal_id)->toBeNull()
        ->and($season->starts_at->toDateString())->toBe('2026-08-10')
        ->and($season->ends_at->toDateString())->toBe(Carbon::parse('2026-08-10')->addWeeks(12)->toDateString())
        ->and(SeasonGoal::query()->where('season_id', $season->id)->count())->toBe(5);

    $metrics = SeasonGoal::query()->where('season_id', $season->id)->pluck('metric')->all();
    $consistency = SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_consistent_weeks')->first();
    expect($metrics)->not->toContain('season_ctl_growth')->and($metrics)->not->toContain('season_race_goal_met')
        ->and($consistency?->target)->toBe(12.0)
        ->and($consistency?->unit)->toBe('weeks');

    $second = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($second->id)->toBe($season->id)
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(SeasonGoal::query()->where('season_id', $season->id)->count())->toBe(5);

    $peeked = nonNull(seasonServiceUnderTest()->peekCurrent($user, Carbon::today()));

    expect($peeked->id)->toBe($season->id)
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(1);

    Carbon::setTestNow($season->ends_at->copy()->addDay()->format('Y-m-d H:i:s'));

    expect(seasonServiceUnderTest()->peekCurrent($user, Carbon::today()))->toBeNull();

    $next = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($next->id)->not->toBe($season->id)
        ->and($next->starts_at->toDateString())->toBe(Carbon::today()->toDateString())
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(2)
        // No gap and no overlap: the new season starts exactly where the old one ended.
        ->and($season->refresh()->ends_at->toDateString())->toBe(Carbon::today()->copy()->subDay()->toDateString());
});

it('opens a race-oriented season ending on race day, keeps it unsettled, follows the race date and gives way to a self-scaled one when the race is cleared', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(9)->toDateString()]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->race_goal_id)->toBe($race->id)
        ->and($season->ends_at->toDateString())->toBe($race->race_date->toDateString());

    $raceMetrics = SeasonGoal::query()->where('season_id', $season->id)->pluck('metric')->all();
    expect($raceMetrics)->toContain('season_race_goal_met')->and($raceMetrics)->not->toContain('season_consistent_weeks');

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->record_settled_at)->toBeNull();

    // The race is edited in place (same row, same id) rather than superseded.
    $race->update(['race_date' => Carbon::today()->addWeeks(13)->toDateString()]);

    $resynced = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($resynced->id)->toBe($season->id)
        ->and($resynced->race_goal_id)->toBe($race->id)
        ->and($resynced->ends_at->toDateString())->toBe($race->refresh()->race_date->toDateString());

    Carbon::setTestNow('2026-08-17 08:00:00');
    // What RaceController::destroy() does: a mass update fires no model events,
    // so both the shared-prop cache and the per-request memo are dropped by hand.
    RaceGoal::query()->where('user_id', $user->id)->update(['completed_at' => now()]);
    app(ResolveActiveRaceAction::class)->forget($user->id);

    $selfScaled = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($selfScaled->id)->not->toBe($season->id)
        ->and($selfScaled->race_goal_id)->toBeNull();
});

it('ends a self-scaled season early and starts a race-oriented one when a race is set mid-season', function (): void {
    $user = User::factory()->create();
    $selfScaled = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    Carbon::setTestNow('2026-08-17 08:00:00'); // a week later
    RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(9)->toDateString()]);

    $raceOriented = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($raceOriented->id)->not->toBe($selfScaled->id)
        ->and($raceOriented->race_goal_id)->not->toBeNull()
        ->and($selfScaled->refresh()->ends_at->toDateString())->toBe('2026-08-16')
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('retargets the season in place, rather than opening a duplicate row, when the race is set the same day the season started', function (): void {
    $user = User::factory()->create();
    $selfScaled = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(3)->toDateString()]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->id)->toBe($selfScaled->id)
        ->and($season->race_goal_id)->toBe($race->id)
        ->and($season->ends_at->toDateString())->toBe($race->race_date->toDateString())
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(SeasonGoal::query()->where('season_id', $season->id)->pluck('metric')->all())->toEqualCanonicalizing([
            'season_sessions_completed',
            'season_quality_completed',
            'season_longest_long_run_km',
            'season_rest_honored',
            'season_race_goal_met',
        ]);
});

it('scales the quality-session target with the athlete\'s own trailing session count', function (): void {
    $user = User::factory()->create();
    foreach (range(0, 3) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($i)->toDateString(),
            'runs' => 6,
            'distance_km' => 50.0,
        ]);
    }

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $qualityGoal = nonNull(SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_quality_completed')->first());

    // A 6-runs/week athlete gets 2 quality slots/week across a 12-week build/deload
    // cycle (3 build weeks at 2 slots + 1 deload week at 0, repeated 3x) = 18.
    expect($qualityGoal->target)->toBe(18.0);
});

it('counts a race season\'s general-zone weeks at their reduced, base-rule quality slot count', function (): void {
    $user = User::factory()->create();
    foreach (range(0, 5) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($i)->toDateString(),
            'runs' => 6,
            'distance_km' => 60.0,
        ]);
    }
    RaceGoal::factory()->for($user)->create(['race_date' => '2027-03-08', 'distance_m' => 10_000]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $qualityGoal = nonNull(SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_quality_completed')->first());

    // 31-week arc: 15 general weeks (11 Build @ 1 slot + 4 Deload @ 0, the last one leading into the block) = 11,
    // 16 block weeks (3 Base @ 1 + 3 Deload @ 0 + 5 Build @ 2 + 3 Peak @ 2 +
    // 2 Taper @ 2) = 23. A general-zone Build week does not count the
    // block's race-mode 2-slot mix.
    expect($qualityGoal->target)->toBe(34.0);
});

it('respects an explicit sessions_per_week preference below the old behavioral floor of 3', function (): void {
    $user = User::factory()->create();
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 2, 'run_days' => null, 'long_run_day' => null]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $sessionsGoal = nonNull(SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_sessions_completed')->first());

    expect($sessionsGoal->target)->toBe(24.0); // 2 sessions/week * 12-week self-scaled horizon
});

function seasonServiceWeeks(User $user, float $km): void
{
    foreach (range(0, 5) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($i)->toDateString(),
            'runs' => 4,
            'distance_km' => $km,
        ]);
    }
}

/** The longest long run the season's own arc prescribes, sized the way the plan sizes it. */
function planLongestLongRunKm(User $user, RaceGoal $race): float
{
    $baselineData = app(TrainingBaseline::class)->forSeason($user, Carbon::today(), Season::query()->where('user_id', $user->id)->sole(), staged: false);
    $weeks = PhaseSchedule::forRace(Carbon::today(), $race->race_date, (float) $race->distance_m);
    $multipliers = PhaseSchedule::volumeMultipliers(array_column($weeks, 'phase'), zones: array_column($weeks, 'zone'));

    return round(Numeric::float(collect($multipliers)->map(
        fn (float $multiplier): float => SegmentGenerator::coreKmFor(SessionType::Long, 0, $baselineData['long_run_km'], $multiplier, $baselineData['long_run_cap_km'], easyFloorKm: $baselineData['easy_floor_km']),
    )->max()), 1);
}

it('opens a race season far from its block with the general goals only, its long-run goal the plan\'s own longest', function (int $distanceM, float $weeklyKm): void {
    $user = User::factory()->create();
    seasonServiceWeeks($user, $weeklyKm);
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2027-03-08', 'distance_m' => $distanceM]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $goals = SeasonGoal::query()->where('season_id', $season->id)->pluck('target', 'metric')->all();

    expect(array_keys($goals))->toEqualCanonicalizing([
        'season_sessions_completed',
        'season_quality_completed',
        'season_longest_long_run_km',
        'season_rest_honored',
    ])
        ->and($goals['season_longest_long_run_km'])->toBe(planLongestLongRunKm($user, $race));
})->with([
    '10K' => [10_000, 40.0],
    'half' => [21_097, 40.0],
    'marathon' => [42_195, 80.0],
    '10K at low volume' => [10_000, 16.0],
]);

/**
 * The audit case: the goal asked for a 12 km long run while the plan peaked at
 * 10.1 km. The goal now reads the plan, and the plan climbs to the 12 km a 10K
 * wants.
 */
it('asks for exactly the long run the plan builds to, which reaches a 10K\'s 12 km', function (): void {
    $user = User::factory()->create();
    seasonServiceWeeks($user, 24.4);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => Carbon::today()->subDay(), 'distance' => 10_000.0]);
    RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString(), 'distance_m' => 10_000]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $goal = SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_longest_long_run_km')->value('target');

    expect($goal)->toBe(12.0)
        ->and($goal)->toBe(planLongestLongRunKm($user, nonNull($season->raceGoal)));
});

it('asks for the long run a runner with short recent runs can build to at 10% a week, short of the full target', function (): void {
    $user = User::factory()->create();
    seasonServiceWeeks($user, 24.4);
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::today()->subDay(),
        'distance' => 5_000.0,
    ]);
    RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString(), 'distance_m' => 10_000]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $goal = SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_longest_long_run_km')->value('target');

    expect($goal)->toBe(10.8)
        ->and($goal)->toBeGreaterThan(app(TrainingBaseline::class)->forUser($user, Carbon::today())['long_run_progression_cap_km']);
});

it('freezes a race season\'s twelve-week actual mean as its volume floor, and gives a self-scaled one none', function (): void {
    $racer = User::factory()->create();
    foreach (range(0, 13) as $i) {
        WeeklySnapshot::factory()->for($racer)->create([
            'week_ending' => Carbon::today()->subWeeks($i)->toDateString(),
            'distance_km' => $i < 12 ? 20.0 + $i : 0.0,
        ]);
    }
    RaceGoal::factory()->for($racer)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString()]);
    $goalless = User::factory()->create();
    seasonServiceWeeks($goalless, 30.0);

    // 20..31 km, the two older empty weeks outside the window.
    expect(seasonServiceUnderTest()->ensureCurrent($racer, Carbon::today())->volume_floor_km)->toBe(25.5)
        ->and(seasonServiceUnderTest()->ensureCurrent($goalless, Carbon::today())->volume_floor_km)->toBeNull();
});

it('backfills a race season\'s missing floor from the weeks before it opened', function (): void {
    $user = User::factory()->create();
    seasonServiceWeeks($user, 30.0);
    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString()]);
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'anchor_weekly_volume_km' => 30.0,
        'starts_at' => Carbon::today()->toDateString(),
        'ends_at' => $race->race_date->toDateString(),
    ]);

    Carbon::setTestNow('2026-08-24 08:00:00');
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-08-16', 'distance_km' => 60.0]);

    expect(seasonServiceUnderTest()->ensureCurrent($user, Carbon::today())->volume_floor_km)->toBe(30.0)
        ->and($season->refresh()->volume_floor_km)->toBe(30.0);
});

it('brings the floor down to the new anchor when the athlete\'s volume collapses', function (): void {
    $user = User::factory()->create();
    seasonServiceWeeks($user, 30.0);
    RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString()]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    expect($season->volume_floor_km)->toBe(30.0);

    Carbon::setTestNow('2026-09-21 08:00:00');
    foreach (range(0, 5) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::parse('2026-09-20')->subWeeks($i)->toDateString(),
            'distance_km' => 10.0,
        ]);
    }

    expect(seasonServiceUnderTest()->ensureCurrent($user, Carbon::today())->volume_floor_km)->toBe(10.0);
});

it('appends the race-margin goal once the block opens, and only once, even for a second caller still holding the pre-append season, leaving the peak-week goal to the forecast', function (): void {
    $user = User::factory()->create();
    seasonServiceWeeks($user, 30.0);
    RaceGoal::factory()->for($user)->create(['race_date' => '2027-03-08', 'distance_m' => 10_000]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    Carbon::setTestNow('2026-11-22 08:00:00');
    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    expect(SeasonGoal::query()->where('season_id', $season->id)->count())->toBe(4);

    Carbon::setTestNow('2026-11-23 08:00:00');
    $callerA = app()->make(SeasonService::class, ['season' => new ResolveSeasonAction()]);
    expect($callerA->peekCurrent($user, Carbon::today())?->block_goals_appended_at)->toBeNull();

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $callerA->ensureCurrent($user, Carbon::today());

    $appended = SeasonGoal::query()->where('season_id', $season->id)->pluck('metric');
    expect($appended)->toHaveCount(5)
        ->and($appended->duplicates())->toBeEmpty();

    $goalQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$goalQueries): void {
        $goalQueries += str_contains($query->sql, 'season_goals') ? 1 : 0;
    });
    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    expect($goalQueries)->toBe(0)
        ->and($season->refresh()->block_goals_appended_at)->not->toBeNull();

    $metrics = SeasonGoal::query()->where('season_id', $season->id)->pluck('metric');
    expect($metrics)->toContain('season_race_goal_met')
        ->and($metrics)->not->toContain('season_peak_weekly_km');
});

it('serves the under-ready line once, counting the block rows through race week', function (int $daysOut, int $distanceM, string $line): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addDays($daysOut)->toDateString(), 'distance_m' => $distanceM]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect(seasonServiceUnderTest()->takeUnderReadyLine($season))->toBe($line)
        ->and($season->refresh()->under_ready_noted_at)->not->toBeNull()
        ->and(seasonServiceUnderTest()->takeUnderReadyLine($season->refresh()))->toBeNull();
})->with([
    '10K with twelve rows to race week' => [77, 10_000, "Twelve weeks is tighter than I'd pick for this one, so we build what we can and race what we've built."],
    'marathon with eighteen rows to race week' => [119, 42_195, "Eighteen weeks is tighter than I'd pick for this one, so we build what we can and race what we've built."],
    'half raced in the season\'s first week' => [5, 21_097, "One week is tighter than I'd pick for this one, so we build what we can and race what we've built."],
]);

it('says nothing about readiness for a full block or a season with no race', function (): void {
    $fullBlock = User::factory()->create();
    RaceGoal::factory()->for($fullBlock)->create(['race_date' => Carbon::today()->addWeeks(15)->toDateString(), 'distance_m' => 10_000]);
    $farOut = User::factory()->create();
    RaceGoal::factory()->for($farOut)->create(['race_date' => Carbon::today()->addWeeks(30)->toDateString(), 'distance_m' => 42_195]);

    foreach ([$fullBlock, $farOut, User::factory()->create()] as $user) {
        $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

        expect(seasonServiceUnderTest()->takeUnderReadyLine($season))->toBeNull()
            ->and($season->refresh()->under_ready_noted_at)->toBeNull();
    }
});

function unscoredRunOn(User $user, Carbon $day): Activity
{
    $activity = Activity::factory()->summaryOnly()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => $day->copy()->setTime(7, 0)]);

    return $activity;
}

it('holds a race season\'s increases when a run inside the chronic-load window is still unscored', function (): void {
    $held = User::factory()->create();
    RaceGoal::factory()->for($held)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString()]);
    unscoredRunOn($held, Carbon::today()->subDays(41));
    $outsideWindow = User::factory()->create();
    RaceGoal::factory()->for($outsideWindow)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString()]);
    unscoredRunOn($outsideWindow, Carbon::today()->subDays(42));
    $goalless = User::factory()->create();
    unscoredRunOn($goalless, Carbon::today()->subDay());

    expect(seasonServiceUnderTest()->ensureCurrent($held, Carbon::today())->increases_held)->toBeTrue()
        ->and(seasonServiceUnderTest()->ensureCurrent($outsideWindow, Carbon::today())->increases_held)->toBeFalse()
        ->and(seasonServiceUnderTest()->ensureCurrent($goalless, Carbon::today())->increases_held)->toBeFalse();
});

it('releases held increases only once the window is scored, and never on an ordinary read', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString()]);
    $run = unscoredRunOn($user, Carbon::today()->subDay());
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    seasonServiceUnderTest()->releaseHeldIncreases($season, $user, Carbon::today());
    $stillHeld = nonNull($season->fresh())->increases_held;

    $run->update(['ingest_state' => IngestState::Detailed]);
    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $heldAfterRead = nonNull($season->fresh())->increases_held;

    seasonServiceUnderTest()->releaseHeldIncreases($season, $user, Carbon::today());

    expect($stillHeld)->toBeTrue()
        ->and($heldAfterRead)->toBeTrue()
        ->and(nonNull($season->fresh())->increases_held)->toBeFalse();
});

it('re-reads under the athlete lock, so a caller holding a stale "no season" read reuses the season another caller opened', function (): void {
    $user = User::factory()->create();
    $callerA = app()->make(SeasonService::class, ['season' => new ResolveSeasonAction()]);
    expect($callerA->peekCurrent($user, Carbon::today()))->toBeNull();

    $openedByB = app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    $seenByA = $callerA->ensureCurrent($user, Carbon::today());

    expect($seenByA->id)->toBe($openedByB->id)
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(SeasonGoal::query()->where('season_id', $openedByB->id)->count())->toBe(5);
});

it('returns the existing season when a create still hits the seasons unique index', function (): void {
    $user = User::factory()->create();
    $existing = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    $staleRead = Mockery::mock(ResolveSeasonAction::class)->makePartial();
    $staleRead->shouldReceive('latest')->with($user->id)->twice()->andReturn(null, $existing);
    $season = app()->make(SeasonService::class, ['season' => $staleRead])->ensureCurrent($user, Carbon::today());

    expect($season->id)->toBe($existing->id)
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(SeasonGoal::query()->where('season_id', $existing->id)->count())->toBe(5);
});

it('re-reads the active race under the lock too, so a pre-lock memoized "no race" read does not stick', function (): void {
    $user = User::factory()->create();
    $staleRace = new ResolveActiveRaceAction();
    expect($staleRace($user->id))->toBeNull();

    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(9)->toDateString()]);

    $season = app()->make(SeasonService::class, ['activeRace' => $staleRace])->ensureCurrent($user, Carbon::today());

    expect($season->race_goal_id)->toBe($race->id);
});

function trailingFollowThrough(User $user, string $lastWeekEnding, float $actualKm, float $prescribedKm): void
{
    foreach (range(0, 5) as $i) {
        $weekEnding = Carbon::parse($lastWeekEnding)->subWeeks($i);
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $weekEnding->toDateString(), 'distance_km' => $actualKm]);
        PlannedSession::factory()->for($user)->create([
            'date' => $weekEnding->copy()->subDay()->toDateString(),
            'session_type' => SessionType::Long,
            'prescribed_km' => $prescribedKm,
        ]);
    }
}

it('keeps the anchor when the athlete followed the prescription down, however far it eased', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 30.0, 'starts_at' => '2026-08-10', 'ends_at' => '2026-11-02']);
    Carbon::setTestNow('2026-09-21 08:00:00');
    trailingFollowThrough($user, '2026-09-20', 10.0, 12.0);

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->anchor_weekly_volume_km)->toBe(30.0);
});

it('re-anchors after a collapse the prescription did not ask for', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 30.0, 'starts_at' => '2026-08-10', 'ends_at' => '2026-11-02']);
    Carbon::setTestNow('2026-09-21 08:00:00');
    trailingFollowThrough($user, '2026-09-20', 10.0, 30.0);

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->anchor_weekly_volume_km)->toBe(10.0);
});

it('hands back the level it stored, to the hundredth, when a season opens or re-anchors', function (): void {
    $user = User::factory()->create();
    foreach ([10.1, 10.0, 10.0, 10.1, 10.1, 10.15] as $i => $km) {
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => Carbon::today()->subDay()->subWeeks($i)->toDateString(), 'distance_km' => $km]);
    }

    $opened = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $storedOnOpening = Season::query()->findOrFail($opened->id)->anchor_weekly_volume_km;
    Season::query()->findOrFail($opened->id)->update(['anchor_weekly_volume_km' => 30.0]);
    $reanchored = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($opened->anchor_weekly_volume_km)->toBe($storedOnOpening)->toBe(10.08)
        ->and($reanchored->anchor_weekly_volume_km)->toBe(Season::query()->findOrFail($opened->id)->anchor_weekly_volume_km)->toBe(10.08);
});

it('carries the anchor into the next season when the athlete followed the prescription', function (): void {
    $user = User::factory()->create();
    Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 30.0, 'starts_at' => '2026-06-29', 'ends_at' => '2026-09-20']);
    Carbon::setTestNow('2026-09-21 08:00:00');
    trailingFollowThrough($user, '2026-09-20', 18.0, 20.0);

    expect(seasonServiceUnderTest()->ensureCurrent($user, Carbon::today())->anchor_weekly_volume_km)->toBe(30.0);
});

it('opens the next season at the trailing actual when the athlete fell short of the prescription', function (): void {
    $user = User::factory()->create();
    Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 30.0, 'starts_at' => '2026-06-29', 'ends_at' => '2026-09-20']);
    Carbon::setTestNow('2026-09-21 08:00:00');
    trailingFollowThrough($user, '2026-09-20', 18.0, 30.0);

    expect(seasonServiceUnderTest()->ensureCurrent($user, Carbon::today())->anchor_weekly_volume_km)->toBe(18.0);
});

it('keeps a race beyond the marathon on general goals with no block goals or under-ready line', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['distance_m' => 80_000, 'race_date' => Carbon::today()->addWeeks(3)->toDateString()]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $metrics = SeasonGoal::query()->where('season_id', $season->id)->pluck('metric')->all();

    expect($metrics)->not->toContain('season_race_goal_met')->and($metrics)->not->toContain('season_peak_weekly_km')
        ->and($season->block_goals_appended_at)->toBeNull()
        ->and(seasonServiceUnderTest()->takeUnderReadyLine($season))->toBeNull();
});

it('settles the closing season\'s record when the next one opens, with a pending race reading as pending', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create([
        'race_date' => Carbon::today()->addWeeks(2)->toDateString(),
        'outcome' => RaceOutcome::Pending,
    ]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    Carbon::setTestNow($race->race_date->copy()->addDay()->setTime(8, 0));
    $race->update(['completed_at' => now()]);
    $next = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($next->id)->not->toBe($season->id)
        ->and($season->refresh()->record_settled_at)->not->toBeNull()
        ->and($season->refresh()->performance_state)->toBe(SeasonPerformance::Pending)
        ->and($season->refresh()->process_pct)->toBeInt()
        ->and($next->performance_state)->toBeNull();
});

/** @return array<string, float> */
function seasonGoalTargets(Season $season): array
{
    return SeasonGoal::query()->where('season_id', $season->id)->get()
        ->mapWithKeys(fn (SeasonGoal $goal): array => [$goal->metric => $goal->target])
        ->all();
}

it('recounts the sessions, quality and rest-day targets at 80% of the season\'s planned rows, rounded up', function (): void {
    $user = User::factory()->create();
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $day = Carbon::today()->copy();
    $plan = [
        ...array_fill(0, 6, SessionType::Easy), SessionType::Long,
        SessionType::Tempo, SessionType::Interval, SessionType::Race,
        ...array_fill(0, 6, SessionType::Rest),
    ];
    foreach ($plan as $type) {
        PlannedSession::factory()->for($user)->create(['date' => $day->toDateString(), 'session_type' => $type]);
        $day->addDay();
    }
    PlannedSession::factory()->for($user)->rest()->create(['date' => $day->toDateString(), 'made_up_on' => $day->copy()->addDay()->toDateString()]);
    PlannedSession::factory()->for($user)->create(['date' => $season->starts_at->copy()->subDay()->toDateString(), 'session_type' => SessionType::Tempo]);
    PlannedSession::factory()->for($user)->create(['date' => $season->ends_at->copy()->addDay()->toDateString(), 'session_type' => SessionType::Tempo]);

    seasonServiceUnderTest()->recountPlannedGoals($user);

    $targets = seasonGoalTargets($season);
    expect($targets['season_sessions_completed'])->toBe(8.0)
        ->and($targets['season_quality_completed'])->toBe(3.0)
        ->and($targets['season_rest_honored'])->toBe(5.0)
        ->and($targets['season_consistent_weeks'])->toBe(12.0);
});

it('drops the goal for a kind the plan never schedules, and brings it back once a plan does', function (): void {
    $user = User::factory()->create();
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->toDateString(), 'session_type' => SessionType::Easy]);
    PlannedSession::factory()->for($user)->rest()->create(['date' => Carbon::tomorrow()->toDateString()]);

    seasonServiceUnderTest()->recountPlannedGoals($user);

    expect(seasonGoalTargets($season))->not->toHaveKey('season_quality_completed')
        ->and(seasonGoalTargets($season)['season_sessions_completed'])->toBe(1.0);

    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->addDays(2)->toDateString(), 'session_type' => SessionType::Tempo]);
    seasonServiceUnderTest()->recountPlannedGoals($user);

    $quality = SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_quality_completed')->firstOrFail();
    expect($quality->target)->toBe(1.0)
        ->and($quality->unit)->toBe('sessions')
        ->and($quality->title)->toBe('Nail your quality sessions');
});

it('sets no quality goal for a season whose only tempo or interval days are time trials', function (): void {
    $user = User::factory()->create();
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->toDateString(), 'session_type' => SessionType::Long]);
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->addDays(2)->toDateString(),
        'session_type' => SessionType::Interval,
        'prescription_race_context' => new TimeTrial(5_000, null)->context(),
    ]);

    seasonServiceUnderTest()->recountPlannedGoals($user);

    expect(seasonGoalTargets($season))->not->toHaveKey('season_quality_completed')
        ->and(seasonGoalTargets($season)['season_sessions_completed'])->toBe(2.0);
});

it('recounts a season closed early on only the rows inside its shortened range before its record settles', function (): void {
    $user = User::factory()->create();
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    foreach (range(0, 9) as $offset) {
        PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->addDays($offset)->toDateString(), 'session_type' => SessionType::Easy]);
    }
    seasonServiceUnderTest()->recountPlannedGoals($user);
    expect(seasonGoalTargets($season)['season_sessions_completed'])->toBe(8.0);

    Carbon::setTestNow(Carbon::today()->addDays(5)->setTime(8, 0));
    RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(10)->toDateString()]);
    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    $season->refresh();
    expect($season->ends_at->toDateString())->toBe(Carbon::yesterday()->toDateString())
        ->and(seasonGoalTargets($season)['season_sessions_completed'])->toBe(4.0)
        ->and($season->record_settled_at)->not->toBeNull();
});

it('keeps the opening targets of a season whose plan was never written', function (): void {
    $user = User::factory()->create();
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $opening = seasonGoalTargets($season);

    seasonServiceUnderTest()->recountPlannedGoals($user);

    expect(seasonGoalTargets($season))->toBe($opening);
});

/** @param list<float> $weeksKm newest first, the first ending the Sunday before today */
function rampHistory(User $user, array $weeksKm): void
{
    foreach ($weeksKm as $i => $km) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subDay()->subWeeks($i)->toDateString(),
            'distance_km' => $km,
        ]);
    }
}

function rampSeason(User $user, float $anchorKm = 30.0): Season
{
    return Season::factory()->for($user)->create(['anchor_weekly_volume_km' => $anchorKm, 'starts_at' => '2026-08-10', 'ends_at' => '2026-12-27']);
}

/** Moves to the next Monday after logging the week just run against what the plan asked of it. */
function rampWeek(User $user, float $actualKm, float $prescribedKm): void
{
    $sunday = Carbon::today()->addDays(6);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $sunday->toDateString(), 'distance_km' => $actualKm]);
    PlannedSession::factory()->for($user)->create(['date' => $sunday->copy()->subDay()->toDateString(), 'session_type' => SessionType::Long, 'prescribed_km' => $prescribedKm]);
    Carbon::setTestNow($sunday->copy()->addDay()->setTime(8, 0));
}

it('starts a return from a break of up to four weeks at half the established level', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->anchor_weekly_volume_km)->toBe(15.0)
        ->and($season->return_level_km)->toBe(30.0)
        ->and($season->return_break_weeks)->toBe(4)
        ->and($season->return_step)->toBe(0)
        ->and($season->return_step_started_at?->toDateString())->toBe('2026-09-21');
});

it('starts a return from a longer break at a third of the established level', function (int $breakWeeks): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [...array_fill(0, $breakWeeks, 2.0), ...array_fill(0, 8, 30.0)]);

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->anchor_weekly_volume_km)->toBe(9.9)
        ->and($season->return_break_weeks)->toBe($breakWeeks);
})->with([6, 10]);

it('leaves the anchor alone while the trailing volume is at least three quarters of the established level', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [24.0, 24.0, 24.0, 24.0, ...array_fill(0, 12, 30.0)]);

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->anchor_weekly_volume_km)->toBe(30.0)
        ->and($season->return_level_km)->toBeNull();
});

it('starts a return when one strong week follows a long low stretch', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user, 6.95);
    rampHistory($user, [16.8, 8.5, 6.6, 7.8, 0.0, 10.0, 10.2, 10.0, 3.4, 5.0, 0.0, 5.0, 0.0, 5.0, 5.2, 18.2, 15.2, 25.7, 22.4, 18.1, 20.5, 16.4, 3.2, 10.1, 7.1, 13.4]);

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->return_level_km)->toBe(19.8)
        ->and($season->return_break_weeks)->toBe(15)
        ->and($season->return_step)->toBe(0)
        ->and($season->anchor_weekly_volume_km)->toBeGreaterThan(6.95);
});

it('opens a season after a break with its return already under way', function (?string $previousEndedAt): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    if ($previousEndedAt !== null) {
        Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 30.0, 'starts_at' => '2026-06-01', 'ends_at' => $previousEndedAt]);
    }
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();

    $opened = $service->ensureCurrent($user, Carbon::today())->refresh();
    $columns = ['anchor_weekly_volume_km', 'return_level_km', 'return_break_weeks', 'return_step', 'return_step_started_at', 'anchor_moved_on', 'anchor_moved_from_km'];
    $asOpened = $opened->only($columns);
    $again = $service->ensureCurrent($user, Carbon::today())->refresh();

    expect($opened->starts_at->toDateString())->toBe('2026-09-21')
        ->and($opened->return_level_km)->toBe(30.0)
        ->and($opened->return_break_weeks)->toBe(4)
        ->and($opened->return_step)->toBe(0)
        ->and($opened->anchor_weekly_volume_km)->toBe(15.0)
        ->and($again->id)->toBe($opened->id)
        ->and($again->only($columns))->toEqual($asOpened);
})->with([
    'first season' => [null],
    'after a season that ended without one' => ['2026-09-20'],
]);

it('brings a race season\'s volume floor down to the trailing mean when its return starts', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000]);
    $service = seasonServiceUnderTest();

    $opened = $service->ensureCurrent($user, Carbon::today())->refresh();
    $columns = ['anchor_weekly_volume_km', 'volume_floor_km', 'return_level_km', 'return_step', 'anchor_moved_on', 'anchor_moved_from_km'];
    $asOpened = $opened->only($columns);
    $again = $service->ensureCurrent($user, Carbon::today())->refresh();

    expect($opened->return_level_km)->toBe(30.0)
        ->and($opened->volume_floor_km)->toBe(round(app(TrainingBaseline::class)->trailingWeeklyVolumeKm($user, Carbon::today()), 2))
        ->and($opened->levelKm())->toBe(15.0)
        ->and($again->only($columns))->toEqual($asOpened)
        ->and($again->levelKm())->toBe(15.0);
});

it('keeps the return a season opened with when a race retargets it the same day', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $opened = $service->ensureCurrent($user, Carbon::today());
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000]);

    $retargeted = $service->ensureCurrent($user, Carbon::today())->refresh();
    $columns = ['anchor_weekly_volume_km', 'volume_floor_km', 'return_level_km', 'return_break_weeks', 'return_step', 'return_step_started_at', 'anchor_moved_on', 'anchor_moved_from_km'];
    $asRetargeted = $retargeted->only($columns);
    $again = $service->ensureCurrent($user, Carbon::today())->refresh();

    expect($retargeted->id)->toBe($opened->id)
        ->and($retargeted->race_goal_id)->toBe($race->id)
        ->and($retargeted->return_level_km)->toBe(30.0)
        ->and($retargeted->anchor_weekly_volume_km)->toBe(15.0)
        ->and($again->only($columns))->toEqual($asRetargeted);
});

it('keeps the level the week opened at when the anchor moves twice in it', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());
    $season->refresh()->update(['anchor_weekly_volume_km' => 10.0]);

    $service->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->anchor_moved_on?->toDateString())->toBe('2026-09-21')
        ->and($season->anchor_weekly_volume_km)->toBe(15.0)
        ->and($season->anchor_moved_from_km)->toBe(30.0);
});

it('counts a new season\'s level as a move from the one before it', function (bool $sameDay): void {
    Carbon::setTestNow('2026-09-23 08:00:00');
    $user = User::factory()->create();
    Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 20.0, 'starts_at' => $sameDay ? '2026-09-23' : '2026-07-01', 'ends_at' => '2026-12-27']);
    rampHistory($user, array_fill(0, 12, 26.0));
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000]);

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today())->refresh();

    expect($season->starts_at->toDateString())->toBe('2026-09-23')
        ->and($season->levelKm())->toBe(26.0)
        ->and($season->anchor_moved_from_km)->toBe(20.0)
        ->and($season->anchor_moved_on?->toDateString())->toBe('2026-09-21');
})->with(['next season' => [false], 'retargeted the day it opened' => [true]]);

it('counts a level raised by a volume floor filled in once the history lands as a move', function (float $weeklyKm, ?float $movedFromKm): void {
    Carbon::setTestNow('2026-09-23 08:00:00');
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000]);
    $signup = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today())->refresh();
    $signupLevelKm = $signup->levelKm();
    rampHistory($user, array_fill(0, 12, $weeklyKm));

    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today())->refresh();

    expect($signupLevelKm)->toBe(15.0)
        ->and($season->volume_floor_km)->toBe($weeklyKm)
        ->and($season->anchor_moved_from_km)->toBe($movedFromKm)
        ->and($season->anchor_moved_on?->toDateString())->toBe($movedFromKm === null ? null : '2026-09-21');
})->with(['over the starting level' => [30.0, 15.0], 'under it' => [14.0, null]]);

it('opens a first season with no move', function (): void {
    $season = seasonServiceUnderTest()->ensureCurrent(User::factory()->create(), Carbon::today());

    expect($season->refresh()->anchor_moved_on)->toBeNull()
        ->and($season->anchor_moved_from_km)->toBeNull();
});

it('reads where a return stands, skipping the steps a race season\'s volume floor already covers', function (?float $floorKm, string $stepStartedAt, ?array $next): void {
    $season = Season::factory()->make(['anchor_weekly_volume_km' => 9.9, 'volume_floor_km' => $floorKm, 'return_level_km' => 30.0, 'return_break_weeks' => 10, 'return_step' => 0, 'return_step_started_at' => $stepStartedAt]);
    $today = Carbon::parse('2026-09-23');

    expect(SeasonService::returnProgress($season, $today))->toBe(['step' => 1, 'steps' => 4, 'next' => $next])
        ->and(SeasonService::returnProgress(Season::factory()->make(), $today))->toBeNull();
})->with([
    'next step' => [null, '2026-09-21', ['km' => 15.0, 'in_weeks' => 3]],
    'two weeks into the step' => [null, '2026-09-07', ['km' => 15.0, 'in_weeks' => 1]],
    'a step held past its weeks' => [null, '2026-08-03', ['km' => 15.0, 'in_weeks' => 1]],
    'floor over two steps' => [22.0, '2026-09-21', ['km' => 25.5, 'in_weeks' => 9]],
    'floor over the old level' => [31.0, '2026-09-21', null],
]);

it('climbs a step only once the step has run its weeks and the athlete followed the last one', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());

    rampWeek($user, 15.0, 15.0);
    $service->ensureCurrent($user, Carbon::today());
    $afterOneWeek = $season->refresh()->return_step;

    rampWeek($user, 15.0, 15.0);
    $service->ensureCurrent($user, Carbon::today());

    expect($afterOneWeek)->toBe(0)
        ->and($season->refresh()->return_step)->toBe(1)
        ->and($season->anchor_weekly_volume_km)->toBe(22.5);
});

it('holds the step after a missed week', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());

    rampWeek($user, 15.0, 15.0);
    rampWeek($user, 0.0, 15.0);
    $service->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->return_step)->toBe(0)
        ->and($season->anchor_weekly_volume_km)->toBe(15.0);
});

it('never falls back to an earlier step as the low weeks behind the ramp pile up', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());
    rampWeek($user, 15.0, 15.0);
    rampWeek($user, 15.0, 15.0);
    $service->ensureCurrent($user, Carbon::today());

    rampWeek($user, 0.0, 22.5);
    $service->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->return_step)->toBe(1)
        ->and($season->return_break_weeks)->toBe(4)
        ->and($season->anchor_weekly_volume_km)->toBe(22.5);
});

it('ends the ramp at the established level after its last step', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());
    foreach ([15.0, 15.0, 20.0, 20.0] as $km) {
        rampWeek($user, $km, $km);
        $service->ensureCurrent($user, Carbon::today());
    }

    expect($season->refresh()->anchor_weekly_volume_km)->toBe(30.0)
        ->and($season->return_level_km)->toBeNull()
        ->and($season->return_step)->toBeNull();
});

it('does not re-arm a finished ramp while the trailing volume catches up to the level', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());
    foreach ([15.0, 15.0, 20.0, 20.0] as $km) {
        rampWeek($user, $km, $km);
        $service->ensureCurrent($user, Carbon::today());
    }

    $service->ensureCurrent($user, Carbon::today());

    expect(app(TrainingBaseline::class)->trailingWeeklyVolumeKm($user, Carbon::today()))->toBeLessThan(22.5)
        ->and($season->refresh()->anchor_weekly_volume_km)->toBe(30.0)
        ->and($season->return_level_km)->toBeNull();
});

it('climbs a return by its steps alone while the athlete runs the plan\'s bigger weeks, past three quarters of the level', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user);
    rampHistory($user, [...array_fill(0, 10, 2.0), ...array_fill(0, 8, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());
    $anchorByWeek = [];
    foreach (range(1, 6) as $week) {
        rampWeek($user, 23.0, 23.0);
        $service->ensureCurrent($user, Carbon::today());
        $anchorByWeek[$week] = $season->refresh()->anchor_weekly_volume_km;
    }

    expect($anchorByWeek)->toBe([1 => 9.9, 2 => 9.9, 3 => 15.0, 4 => 15.0, 5 => 15.0, 6 => 21.0])
        ->and(app(TrainingBaseline::class)->trailingWeeklyVolumeKm($user, Carbon::today()))->toBeGreaterThan(22.5)
        ->and($season->return_level_km)->toBe(30.0)
        ->and($season->return_step)->toBe(2);
});

it('opens the next season mid-return at the return\'s own anchor, not the trailing mean of the plan\'s weeks', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 30.0, 'starts_at' => '2026-07-06', 'ends_at' => '2026-10-25']);
    rampHistory($user, [...array_fill(0, 10, 2.0), ...array_fill(0, 8, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());
    foreach (range(1, 5) as $week) {
        rampWeek($user, 20.0, 20.0);
        $service->ensureCurrent($user, Carbon::today());
    }

    $next = $service->ensureCurrent($user, Carbon::today())->refresh();

    expect($next->starts_at->toDateString())->toBe('2026-10-26')
        ->and(app(TrainingBaseline::class)->trailingWeeklyVolumeKm($user, Carbon::today()))->toBe(20.0)
        ->and($next->anchor_weekly_volume_km)->toBe(15.0)
        ->and($next->return_step)->toBe(1);
});

it('opens a race season mid-return with its floor no higher than the return\'s anchor', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    rampSeason($user);
    rampHistory($user, [...array_fill(0, 10, 2.0), ...array_fill(0, 8, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());
    foreach (range(1, 5) as $week) {
        rampWeek($user, 20.0, 20.0);
        $service->ensureCurrent($user, Carbon::today());
    }
    RaceGoal::factory()->for($user)->create(['race_date' => '2027-01-31', 'distance_m' => 10_000]);

    $raceSeason = $service->ensureCurrent($user, Carbon::today())->refresh();
    $again = $service->ensureCurrent($user, Carbon::today())->refresh();

    expect($raceSeason->starts_at->toDateString())->toBe('2026-10-26')
        ->and($raceSeason->anchor_weekly_volume_km)->toBe(15.0)
        ->and($raceSeason->volume_floor_km)->toBe(15.0)
        ->and($raceSeason->levelKm())->toBe(15.0)
        ->and($again->id)->toBe($raceSeason->id)
        ->and($again->volume_floor_km)->toBe(15.0)
        ->and($again->levelKm())->toBe(15.0);
});

it('starts no return for a steady runner whose history holds one or two outlier weeks', function (array $outlierWeeks): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user, 25.0);
    rampHistory($user, array_map(static fn (int $i): float => in_array($i, $outlierWeeks, true) ? 100.0 : 25.0, range(0, 19)));

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->return_level_km)->toBeNull()
        ->and($season->anchor_weekly_volume_km)->toBe(25.0);
})->with(['one' => [[8]], 'two' => [[8, 9]]]);

it('arms a ramp without lowering the anchor of an athlete who followed the plan under three quarters of the level', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $season = rampSeason($user, 20.0);
    rampHistory($user, [8.0, 8.0, 8.0, 8.0, ...array_fill(0, 12, 30.0)]);
    foreach (range(0, 3) as $i) {
        PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->subDays(2)->subWeeks($i)->toDateString(), 'session_type' => SessionType::Long, 'prescribed_km' => 8.0]);
    }

    seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    expect($season->refresh()->return_level_km)->toBe(30.0)
        ->and($season->return_step)->toBe(0)
        ->and($season->anchor_weekly_volume_km)->toBe(20.0);
});

it('carries a ramp across a self-scaled rollover without re-arming it or falling back', function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    $first = Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 30.0, 'starts_at' => '2026-07-06', 'ends_at' => '2026-09-27']);
    rampHistory($user, [2.0, 2.0, 2.0, 2.0, ...array_fill(0, 12, 30.0)]);
    $service = seasonServiceUnderTest();
    $service->ensureCurrent($user, Carbon::today());

    rampWeek($user, 15.0, 15.0);
    $next = $service->ensureCurrent($user, Carbon::today());
    $carried = [$next->return_level_km, $next->return_break_weeks, $next->return_step, $next->return_step_started_at?->toDateString(), $next->anchor_weekly_volume_km];

    rampWeek($user, 15.0, 15.0);
    $service->ensureCurrent($user, Carbon::today());

    expect($next->id)->not->toBe($first->id)
        ->and($carried)->toBe([30.0, 4, 0, '2026-09-21', 15.0])
        ->and($next->refresh()->return_step)->toBe(1)
        ->and($next->anchor_weekly_volume_km)->toBe(22.5);
});

it('waits for a peak-week target only in a race season whose block has opened, with a week ahead to size a new goal from', function (?string $raceDate, ?string $frozenAt, bool $hasGoal, bool $awaits): void {
    $user = User::factory()->create();
    if ($raceDate !== null) {
        RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => 10_000]);
    }
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    if ($hasGoal) {
        SeasonGoal::factory()->for($season)->create(['metric' => 'season_peak_weekly_km', 'target' => 20.0, 'target_frozen_at' => $frozenAt]);
    }

    expect(seasonServiceUnderTest()->awaitingPeakWeekTarget($user, Carbon::today())?->id)->toBe($awaits ? $season->id : null);
})->with([
    'block open, no goal yet' => ['2026-10-18', null, false, true],
    'block open, goal on the season-start figure' => ['2026-10-18', null, true, true],
    'block open, goal frozen' => ['2026-10-18', '2026-08-03 08:00:00', true, false],
    'race this week, no week ahead for a new goal' => ['2026-08-15', null, false, false],
    'race this week, goal on the season-start figure' => ['2026-08-15', null, true, true],
    'race next week, no week before it for a new goal' => ['2026-08-22', null, false, false],
    'race next week, goal on the season-start figure' => ['2026-08-22', null, true, true],
    'block not open yet' => ['2027-03-08', null, false, false],
    'no race' => [null, null, false, false],
]);

it('creates the peak-week goal from the biggest week ahead and freezes it, never moving a frozen target', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-18', 'distance_m' => 10_000]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    seasonServiceUnderTest()->freezePeakWeekGoal($season, ['2026-08-17' => 18.04, '2026-08-24' => 19.76, '2026-08-31' => 12.0]);
    seasonServiceUnderTest()->freezePeakWeekGoal($season, ['2026-08-17' => 30.0]);

    $goal = SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_peak_weekly_km')->sole();
    expect($goal->target)->toBe(19.8)
        ->and($goal->title)->toBe('Run your peak training week')
        ->and($goal->unit)->toBe('km')
        ->and($goal->target_frozen_at?->toDateTimeString())->toBe('2026-08-10 08:00:00');
});

it('creates no peak-week goal when no week before race week is left ahead', function (string $raceDate, array $kmByWeek): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => 10_000]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    seasonServiceUnderTest()->freezePeakWeekGoal($season, $kmByWeek);

    expect(SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_peak_weekly_km')->exists())->toBeFalse();
})->with([
    'race this week' => ['2026-08-15', []],
    'race next week' => ['2026-08-22', ['2026-08-17' => 25.0]],
]);

it('sizes the peak-week goal from the biggest week before race week, never the race week itself', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-18', 'distance_m' => 21_097]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());

    seasonServiceUnderTest()->freezePeakWeekGoal($season, ['2026-09-28' => 24.0, '2026-10-05' => 22.5, '2026-10-12' => 31.1]);

    expect(SeasonGoal::query()->where('season_id', $season->id)->where('metric', 'season_peak_weekly_km')->sole()->target)->toBe(24.0);
});

it('resets a goal still on its season-start figure once, but keeps the figure of one already reached', function (float $bestWeekKm, array $kmByWeek, float $target): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-18', 'distance_m' => 10_000]);
    $season = seasonServiceUnderTest()->ensureCurrent($user, Carbon::today());
    $goal = SeasonGoal::factory()->for($season)->create(['metric' => 'season_peak_weekly_km', 'target' => 12.2, 'target_frozen_at' => null]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-08-16', 'distance_km' => $bestWeekKm]);

    seasonServiceUnderTest()->freezePeakWeekGoal($season, $kmByWeek);
    seasonServiceUnderTest()->freezePeakWeekGoal($season, ['2026-08-17' => 40.0]);

    expect($goal->refresh()->target)->toBe($target)
        ->and($goal->target_frozen_at)->not->toBeNull();
})->with([
    'not reached: the forecast' => [11.0, ['2026-08-17' => 18.6], 18.6],
    'reached: kept' => [12.2, ['2026-08-17' => 18.6], 12.2],
    'not reached, no week ahead: kept' => [11.0, [], 12.2],
    'not reached, only race week ahead: kept' => [11.0, ['2026-10-12' => 31.1], 12.2],
]);

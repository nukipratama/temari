<?php

declare(strict_types=1);

use App\Enums\IntervalsIcuSyncStatus;
use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Models\IntervalsIcuConnection;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\Season;
use App\Models\StoryLine;
use App\Models\User;
use App\Services\Run\Plan\ClampNarrationContext;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\PersonalRecords;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(RefreshDatabase::class);

it('renders for a user with no synced activities', function (): void {
    $user = User::factory()->create();

    $scans = 0;
    DB::listen(function (QueryExecuted $query) use (&$scans): void {
        if (str_contains($query->sql, 'trimp_sum')) {
            $scans++;
        }
    });

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Home')
            ->where('auth.user.first_name', explode(' ', (string) $user->name)[0])
            ->missing('load')
            ->where('hasRuns', false)
            ->missing('trendAnalysis')
            ->missing('weeklyRecap')
            ->where('weekPlan', null)
            ->missing('restDayEasePace'));

    expect($scans)->toBe(1);
});

// Home reads this prop for one thing: whether the empty state is drawn. It used
// to ship an eight-row, eight-column select of rows nothing rendered.
it('answers the empty state with a boolean, hydrating no run rows', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create();

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->where('hasRuns', true));

    $existsProbes = array_filter(
        $queries,
        fn (string $sql): bool => str_contains($sql, 'select exists') && str_contains($sql, '`activity_details`'),
    );
    $eightRowSelects = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'limit 8'));

    expect($existsProbes)->toHaveCount(1)
        ->and($eightRowSelects)->toBeEmpty();
});

/**
 * `snapshot` is a single row — `TrainingLoadCard` takes one `WeeklySnapshot | null`.
 * The row it keeps is the current week's own, never a trailing one.
 */
it('reads the weekly snapshots once and shows this week\'s', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 14) as $weeksAgo) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($weeksAgo)->toDateString(),
        ]);
    }

    $thisWeek = Carbon::today()->endOfWeek(Carbon::SUNDAY)->toDateString();
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $thisWeek]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('snapshot.week_ending', $thisWeek));

    // Narrowed to the hydrating read; the briefing runs its own projection
    // (`select week_ending ... and runs > ?`) over the same table.
    $snapshotReads = array_values(array_filter(
        $queries,
        fn (string $sql): bool => str_contains($sql, 'select * from `weekly_snapshots`'),
    ));

    expect($snapshotReads)->toHaveCount(1);
});

// Vibe, the briefing and the readiness clamp each ask TrainingLoad::summary()
// for the same user/date/window; the scoped memo (AppServiceProvider) must
// collapse the 365-day daily scan to one read, for a no-run athlete's null
// summary too.
it('reads the training-load daily scan once per request for an athlete with history', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'trimp_edwards' => 80.0,
        'start_date_local' => Carbon::now(),
    ]);

    $scans = 0;
    DB::listen(function (QueryExecuted $query) use (&$scans): void {
        if (str_contains($query->sql, 'trimp_sum')) {
            $scans++;
        }
    });

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->component('Home'));

    expect($scans)->toBe(1);
});

it('reuses the same daily greeting on a second open within the day', function (): void {
    Carbon::setTestNow('2026-05-11 12:00:00');
    $user = User::factory()->create();

    $this->actingAs($user)->get('/')->assertSuccessful();
    $this->actingAs($user)->get('/')->assertSuccessful();

    expect(StoryLine::query()
        ->where('user_id', $user->id)
        ->where('kind', StoryLine::KIND_DAILY_GREETING)
        ->where('for_date', '2026-05-11')
        ->count())->toBe(1);

    Carbon::setTestNow();
});

/**
 * Every briefing trigger on this page (`SuggestionCard`, `KataTemariCompact`)
 * polls `router.reload({ only: ['briefing'] })` every
 * 3-15s while the analysis generates. Behind closures, Inertia skips the
 * eight-row recent-run fetch and the weekly-snapshot read for props the
 * reload never asked for.
 */
it('does not fetch recent runs or weekly snapshots on a briefing-only partial reload', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);
    WeeklySnapshot::factory()->for($user)->create();

    $headers = briefingOnlyHeaders($this->actingAs($user));

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $response = $this->actingAs($user)->get('/', $headers)->assertSuccessful();

    $recentRunFetches = array_filter(
        $queries,
        fn (string $sql): bool => str_contains($sql, 'select exists') && str_contains($sql, '`activity_details`'),
    );
    $snapshotReads = array_filter($queries, fn (string $sql): bool => str_contains($sql, '`weekly_snapshots`'));

    expect($recentRunFetches)->toBeEmpty()
        ->and($snapshotReads)->toBeEmpty();

    $response->assertJsonPath('component', 'Home');
    // The one prop the poll does name still has to resolve.
    $response->assertJsonPath('props.briefing.mood', fn (mixed $mood): bool => is_string($mood));
    foreach (['snapshot', 'hasRuns', 'weekPlan'] as $skipped) {
        $response->assertJsonMissingPath("props.{$skipped}");
    }
});

it('still returns every dashboard prop on a full page load', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => Carbon::today()->endOfWeek(Carbon::SUNDAY)->toDateString(),
    ]);

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Home')
            ->has('briefing')
            ->has('snapshot')
            ->where('hasRuns', true)
            ->has('pastYouTrend')
            ->has('weekPlan')
            ->where('weekSize', null)
            ->missing('load'));
});

it('says why the week is this size in a week when the level moved, with only the line and its numbers', function (): void {
    Carbon::setTestNow('2026-08-12');
    $user = User::factory()->create();
    Season::factory()->for($user)->create(['anchor_weekly_volume_km' => 24.0, 'anchor_moved_from_km' => 20.0, 'anchor_moved_on' => '2026-08-10', 'starts_at' => '2026-07-13']);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-12', 'volume_multiplier' => 1.0]);

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->has('weekSize', fn (Assert $weekSize) => $weekSize
                ->where('line', 'your plan moved up this week, from 20 to 24 km.')
                ->has('facts.0', fn (Assert $fact) => $fact->hasAll(['label', 'value', 'note'])))
            ->etc());
});

it('does not ship restDayEasePace on a day that is not a planned rest day', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Easy,
    ]);

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->missing('restDayEasePace'));

    Carbon::setTestNow();
});

it('defers restDayEasePace on a planned rest day, resolving only on the named partial reload', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Rest,
    ]);

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->missing('restDayEasePace'));

    $response = $this->actingAs($user)->get(
        '/',
        inertiaPartialHeaders($this->actingAs($user), '/', 'Home', 'restDayEasePace'),
    )->assertSuccessful();

    $response->assertJsonPath('component', 'Home');
    $response->assertJsonPath('props.restDayEasePace', null);

    Carbon::setTestNow();
});

/**
 * Partial-reload headers mimicking the briefing poller's
 * `router.reload({ only: ['briefing'] })`. See `inertiaVersionFor` in
 * tests/Feature/Runs/RunControllerTest.php for why the version is read off a
 * real HTML response.
 *
 * @param  TestCase  $actingAs  The authenticated test case.
 * @return array<string, string>
 */
function briefingOnlyHeaders(TestCase $actingAs): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => inertiaVersionFor($actingAs, '/'),
        'X-Inertia-Partial-Component' => 'Home',
        'X-Inertia-Partial-Data' => 'briefing',
    ];
}

// Home reaches the same collaborators from six independent prop closures, so
// the count is a budget rather than an exact figure: it is allowed to move with
// the page, but a memoization regression (Vibe or the active race resolving per
// caller again) shows up here as several statements at once.
//
// The budget is the steady-state request the athlete almost always makes, so
// the caches are warmed by a first pass that is not counted. Scoped resolvers
// must be forgotten between the two the way a real second request forgets them,
// or the memos carry over and the count reads lower than any request ever is.
// Today is a rest day, so the readiness clamp stays out of it; the clamped day
// is budgeted by the test below.
it('paints Home inside its query budget', function (): void {
    Carbon::setTestNow('2026-09-09 09:00:00');
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['completed_at' => null]);
    foreach (range(1, 6) as $daysAgo) {
        $activity = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => Carbon::today()->subDays($daysAgo),
            'distance' => $daysAgo === 3 ? 10_000.0 : 8000.0,
            'trimp_edwards' => 70.0,
            ...($daysAgo === 3 ? ['stream_summary' => ['per_km' => array_fill(0, 10, ['pace' => '6:00', 'elapsed_sec' => 360, 'distance_m' => 1000])]] : []),
        ]);
    }
    app(PersonalRecords::class)->storeWholeRunRecords($user);
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => Carbon::today()->startOfWeek(Carbon::MONDAY)->subDay()->toDateString(),
    ]);
    foreach (range(0, 6) as $offset) {
        $date = Carbon::today()->startOfWeek(Carbon::MONDAY)->addDays($offset);
        PlannedSession::factory()->for($user)->create([
            'date' => $date->toDateString(),
            'pinned' => true,
            ...($date->isToday() ? ['session_type' => 'rest'] : []),
        ]);
    }

    $this->actingAs($user)->get('/')->assertSuccessful();
    $this->app->forgetScopedInstances();

    $queries = 0;
    $fitnessQueries = [];
    $readinessQueries = ['stress' => 0];
    DB::listen(function (QueryExecuted $query) use (&$queries, &$fitnessQueries, &$readinessQueries): void {
        $queries++;
        foreach (['performance_evidence', 'fitness_anchors'] as $table) {
            if (str_contains($query->sql, '`'.$table.'`')) {
                $fitnessQueries[$table] = ($fitnessQueries[$table] ?? 0) + 1;
            }
        }
        if (str_contains($query->sql, '`activity_details`.`stream_summary`')
            && str_contains($query->sql, '`activity_details`.`has_heartrate`')) {
            $readinessQueries['stress']++;
        }
    });

    $this->actingAs($user)->get('/')->assertSuccessful();

    // 17: the fixture carries the real previous Sunday, so
    // BriefingContext::lastWeekToDate() runs its read.
    // 18: a pinned today still runs the readiness check, including its
    // hydration-backlog read.
    // 19: the controller reads today's own session_type once to decide
    // whether restDayEasePace's deferred prop is worth adding at all.
    // 24: BriefingContext::prescribedKmToDate reads this week's planned sessions.
    // 25: Home asks about a passed race still waiting on its outcome.
    // 27: the supported VDOT reads the athlete's hard efforts, and with one on file
    // also reads the quality sessions that corroborate it.
    // 28: Home asks about a time trial still waiting on its answer.
    expect($queries)->toBeLessThanOrEqual(28);
    expect($fitnessQueries)->toBe(['performance_evidence' => 1, 'fitness_anchors' => 1]);
    expect($readinessQueries)->toBe(['stress' => 1]);

    Carbon::setTestNow();
});

// clampVoiceFor is resolved once, not inside the per-day `->map()`, so a day
// the readiness ceiling stepped down costs one read, not seven.
it('reads the clamp line once on a clamped day', function (): void {
    Carbon::setTestNow('2026-09-10 09:00:00');
    $user = User::factory()->create();

    // A run already in the bag caps readiness at easy-only, which an interval
    // session is above.
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::today()->setHour(6)]);

    foreach (range(0, 6) as $offset) {
        PlannedSession::factory()->for($user)->create([
            'date' => Carbon::today()->startOfWeek(Carbon::MONDAY)->addDays($offset)->toDateString(),
            'session_type' => SessionType::Interval,
            'pinned' => false,
        ]);
    }

    $clampReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$clampReads): void {
        $clampReads += str_contains($query->sql, 'from `planned_sessions` where `user_id` = ? and `date` = ? limit 1')
            && array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), fn (array $frame): bool => ($frame['class'] ?? null) === ClampNarrationContext::class) ? 1 : 0;
    });

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->has('weekPlan.days', 7));

    expect($clampReads)->toBe(1);

    Carbon::setTestNow();
});

/**
 * A Saturday signup whose backfill has written the weeks behind it but not the
 * open one. The week card reads `snapshot.distance_km` as this week's actual
 * against `weekPlan.planned_km_this_week`, so a trailing row would state a
 * different week's total as this week's.
 */
it('ships no week snapshot while the current week has none yet', function (): void {
    Carbon::setTestNow('2026-05-16 09:00:00');
    $user = User::factory()->create();

    foreach (['2026-05-10', '2026-05-03'] as $weekEnding) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => $weekEnding,
            'distance_km' => 42.0,
        ]);
    }

    foreach (['2026-05-16', '2026-05-17'] as $date) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'session_type' => SessionType::Easy,
        ]);
    }

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->where('snapshot', null));
});

it('ships the current week snapshot once the open week has one', function (): void {
    Carbon::setTestNow('2026-05-16 09:00:00');
    $user = User::factory()->create();

    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-10', 'distance_km' => 42.0]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-17', 'distance_km' => 12.0]);

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('snapshot.week_ending', '2026-05-17')
            ->where('snapshot.distance_km', 12)
            ->missing('snapshot.created_at')
            ->missing('snapshot.updated_at'));
});

// The budget above is one shallow athlete. This holds the count flat as the
// history behind the athlete grows, so a per-day or per-week read cannot hide
// under it until a long season makes it expensive.
it('keeps Home\'s query count flat as training history deepens', function (): void {
    expect(steadyHomeQueries($this, homeHistoryFixture(12)))
        ->toBeLessThanOrEqual(steadyHomeQueries($this, homeHistoryFixture(1)));
});

function homeHistoryFixture(int $weeks): User
{
    $user = User::factory()->create();
    $thisWeek = Carbon::today()->startOfWeek(Carbon::MONDAY);
    RaceGoal::factory()->for($user)->create(['race_date' => $thisWeek->copy()->addWeeks(8), 'completed_at' => null]);
    Season::factory()->for($user)->create(['starts_at' => $thisWeek->copy()->subWeeks($weeks), 'ends_at' => $thisWeek->copy()->addWeeks(8)]);

    foreach (range(1, $weeks) as $weeksAgo) {
        $weekStart = $thisWeek->copy()->subWeeks($weeksAgo);
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->toDateString()]);
        foreach (range(0, 6) as $offset) {
            $date = $weekStart->copy()->addDays($offset);
            PlannedSession::factory()->for($user)->scored()->create([
                'date' => $date->toDateString(),
                'session_type' => $offset === 5 ? SessionType::Long : SessionType::Easy,
            ]);
            $activity = Activity::factory()->for($user)->analyzed()->create();
            ActivityDetail::factory()->for($activity)->create(['start_date_local' => $date->copy()->setHour(6), 'distance' => 8000.0]);
        }
    }

    foreach (range(0, 6) as $offset) {
        PlannedSession::factory()->for($user)->pinned()->create(['date' => $thisWeek->copy()->addDays($offset)->toDateString()]);
    }

    return $user;
}

function steadyHomeQueries(TestCase $test, User $user): int
{
    $test->actingAs($user)->get('/')->assertSuccessful();
    app()->forgetScopedInstances();

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $test->actingAs($user)->get('/')->assertSuccessful();

    return $queries;
}

it('asks Home about the newest passed race still waiting on its outcome, never another athlete\'s', function (): void {
    Carbon::setTestNow('2026-10-06 08:00:00');
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-04', 'name' => 'Bandung Half', 'outcome' => RaceOutcome::Pending, 'completed_at' => '2026-10-04 23:00:00']);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-09-06', 'name' => 'Old 10K', 'outcome' => RaceOutcome::Confirmed, 'completed_at' => '2026-09-06 23:00:00']);
    RaceGoal::factory()->for(User::factory())->create(['race_date' => '2026-10-05', 'outcome' => RaceOutcome::Pending, 'completed_at' => '2026-10-05 23:00:00']);

    $this->actingAs($user)->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->where('pendingRaceOutcome.name', 'Bandung Half')
            ->where('pendingRaceOutcome.race_date', '2026-10-04'));

    Carbon::setTestNow();
});

it('does not ask how a race went on the morning of the race itself', function (): void {
    Carbon::setTestNow('2026-10-04 06:00:00');
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-04', 'outcome' => RaceOutcome::Pending, 'completed_at' => null]);

    $this->actingAs($user)->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('pendingRaceOutcome', null));

    Carbon::setTestNow();
});

it('ships no effort prompt to Today, even with an unscored run', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['perceived_effort' => null]);

    $this->actingAs($user)->get('/')
        ->assertInertia(fn (Assert $page) => $page->missing('effortPrompt'));
});

it("ships where today's intervals.icu workout stands", function (Closure $connect, ?string $expected): void {
    Carbon::setTestNow('2026-10-14 09:00:00');
    $user = User::factory()->create();
    $connect($user);

    $this->actingAs($user)->get('/')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->where('intervalsIcu', $expected));
})->with([
    'not connected' => [fn (User $user) => null, null],
    'sent today' => [fn (User $user) => IntervalsIcuConnection::factory()->for($user)->create(['synced_on' => '2026-10-14', 'sync_status' => IntervalsIcuSyncStatus::Sent]), 'sent'],
    'not sent today' => [fn (User $user) => IntervalsIcuConnection::factory()->for($user)->create(['synced_on' => '2026-10-14', 'sync_status' => IntervalsIcuSyncStatus::NoThresholdHeartRate]), 'no_threshold_hr'],
    'only synced yesterday' => [fn (User $user) => IntervalsIcuConnection::factory()->for($user)->create(['synced_on' => '2026-10-13', 'sync_status' => IntervalsIcuSyncStatus::Sent]), null],
    'broken key' => [fn (User $user) => IntervalsIcuConnection::factory()->for($user)->broken()->create(), 'broken'],
]);

it('ships the cached weather line without calling Open-Meteo, and null when there is none', function (): void {
    Http::fake();
    Carbon::setTestNow('2026-06-03 05:00:00');
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => '2026-06-03', 'session_type' => SessionType::Easy, 'skipped' => false]);

    $this->actingAs($user)->get('/')->assertInertia(fn (Assert $page) => $page->where('weatherLine', null));

    $wet = ['rain_pct' => 90.0, 'rain_mm' => 3.0, 'feels_c' => 31.0, 'usual_feels_c' => 31.0];
    Cache::put("run-forecast:v1:{$user->id}:2026-06-03", array_fill(0, 24, $wet), 3600);

    $this->actingAs($user)->get('/')->assertInertia(fn (Assert $page) => $page->where('weatherLine', ['kind' => 'rain', 'line' => 'rain likely at 6 am']));
    Http::assertNothingSent();
    Carbon::setTestNow();
});

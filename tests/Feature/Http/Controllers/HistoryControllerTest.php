<?php

declare(strict_types=1);

use App\Enums\Mood;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\StoryLine;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\AI\AnalysisType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(RefreshDatabase::class);

// Telegram routing requires a configured bot token, the same precondition
// AnalysisReadyNotification enforces, so these tests satisfy it rather than
// route to a channel that could not actually send.
beforeEach(function (): void {
    config(['services.telegram.bot_token' => 'test-bot-token']);
});

it('retired the standalone /activities and /calendar routes outright', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/activities')->assertNotFound();
    $this->actingAs($user)->get('/calendar')->assertNotFound();
});

it('defaults to the list view when ?view is absent or unknown', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/history')
        ->assertInertia(fn (Assert $page) => $page->where('activeView', 'list'));

    $this->actingAs($user)->get('/history?view=bogus')
        ->assertInertia(fn (Assert $page) => $page->where('activeView', 'list'));
});

it('paints the shell with every heavy block deferred', function (): void {
    $user = User::factory()->create();
    $run = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($run)->create(['start_date_local' => Carbon::now()]);

    $this->actingAs($user)->get('/history')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('History')
            ->where('activeView', 'list')
            ->missing('runs')
            ->missing('weeklySnapshots')
            ->etc());
});

it('lists the user\'s analyzed runs in reverse chronological order', function (): void {
    $user = User::factory()->create();
    $older = Activity::factory()->for($user)->analyzed()->create();
    $newer = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($older)->create(['name' => 'Older Run', 'start_date_local' => Carbon::now()->subDays(2)]);
    ActivityDetail::factory()->for($newer)->create(['name' => 'Newer Run', 'start_date_local' => Carbon::now()]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'activeView,runs'))
        ->assertSuccessful()
        ->assertJsonPath('component', 'History')
        ->assertJsonPath('props.activeView', 'list')
        ->assertJsonCount(2, 'props.runs')
        ->assertJsonPath('props.runs.0.detail.name', 'Newer Run')
        ->assertJsonPath('props.runs.1.detail.name', 'Older Run');
});

it('stamps each run\'s effort onto its detail and never ships stream_summary to the client', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::now(),
        'workout_type' => null,
        'stream_summary' => ['zones' => []],
    ]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'activeView,runs'))
        ->assertSuccessful()
        ->assertJsonPath('props.runs.0.detail.effort', 'unknown')
        ->assertJsonMissingPath('props.runs.0.detail.stream_summary');
});

it('ships whether each run has a saved effort score, never the score itself', function (): void {
    $user = User::factory()->create();
    $rated = Activity::factory()->for($user)->analyzed()->create();
    $unrated = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($rated)->create(['start_date_local' => Carbon::now()->subDay(), 'perceived_effort' => 7]);
    ActivityDetail::factory()->for($unrated)->create(['start_date_local' => Carbon::now(), 'perceived_effort' => null]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'activeView,runs'))
        ->assertSuccessful()
        ->assertJsonPath('props.runs.0.detail.has_perceived_effort', false)
        ->assertJsonPath('props.runs.1.detail.has_perceived_effort', true)
        ->assertJsonMissingPath('props.runs.1.detail.perceived_effort');
});

it('sends no narration, moods or lifetime totals with the list, even when asked', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);
    StoryLine::factory()->for($activity)->create(['kind' => StoryLine::KIND_POST_RUN, 'mood' => Mood::Easy]);
    Analysis::factory()->done('A strong run')->create([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'discriminator' => null,
    ]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'runs,notes,moods,lifetime'))
        ->assertSuccessful()
        ->assertJsonCount(1, 'props.runs')
        ->assertJsonMissingPath('props.notes')
        ->assertJsonMissingPath('props.moods')
        ->assertJsonMissingPath('props.lifetime')
        ->assertDontSee('A strong run');
});

it('sends where each run happened, or null when it has no place', function (): void {
    $user = User::factory()->create();
    $placed = Activity::factory()->for($user)->analyzed()->create();
    $unplaced = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($placed)->create(['start_date_local' => Carbon::now()->subDay(), 'location_name' => 'Senayan, Jakarta Pusat']);
    ActivityDetail::factory()->for($unplaced)->create(['start_date_local' => Carbon::now(), 'location_name' => null]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'runs'))
        ->assertSuccessful()
        ->assertJsonPath('props.runs.0.detail.location_name', null)
        ->assertJsonPath('props.runs.1.detail.location_name', 'Senayan, Jakarta Pusat');
});

it('sends each run only the activity fields the list reads', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'runs'))
        ->assertSuccessful()
        ->assertJsonPath('props.runs.0.id', $activity->id)
        ->assertJsonPath('props.runs.0.detail.activity_id', $activity->id)
        ->assertJsonMissingPath('props.runs.0.user_id')
        ->assertJsonMissingPath('props.runs.0.strava_external_id')
        ->assertJsonMissingPath('props.runs.0.analyzed_at')
        ->assertJsonMissingPath('props.runs.0.ingest_state')
        ->assertJsonMissingPath('props.runs.0.created_at')
        ->assertJsonMissingPath('props.runs.0.updated_at')
        ->assertJsonMissingPath('props.runs.0.fetched_at')
        ->assertJsonMissingPath('props.runs.0.milestones_detected_at')
        ->assertJsonMissingPath('props.runs.0.detail_fail_count')
        ->assertJsonMissingPath('props.runs.0.run_card')
        ->assertJsonMissingPath('props.runs.0.detail.summary_polyline')
        ->assertJsonMissingPath('props.runs.0.detail.average_heartrate')
        ->assertJsonMissingPath('props.runs.0.detail.trimp_edwards')
        ->assertJsonMissingPath('props.runs.0.detail.workout_type');
});

it('renders the empty state when the user has no analyzed runs yet', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'activeView,runs,rangeFilter'))
        ->assertSuccessful()
        ->assertJsonPath('component', 'History')
        ->assertJsonPath('props.activeView', 'list')
        ->assertJsonPath('props.runs', [])
        ->assertJsonPath('props.rangeFilter', '8w');
});

it('excludes runs outside the requested range', function (): void {
    $user = User::factory()->create();
    $recent = Activity::factory()->for($user)->analyzed()->create();
    $ancient = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($recent)->create(['name' => 'Recent', 'start_date_local' => Carbon::now()->subDays(10)]);
    ActivityDetail::factory()->for($ancient)->create(['name' => 'Ancient', 'start_date_local' => Carbon::now()->subDays(200)]);

    // Default 8w window excludes the 200-day-old run.
    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'runs'))
        ->assertJsonCount(1, 'props.runs')
        ->assertJsonPath('props.runs.0.detail.name', 'Recent');

    // 1y window includes both.
    $this->actingAs($user)
        ->get('/history?range=1y', inertiaPartialHeaders($this->actingAs($user), '/history?range=1y', 'History', 'runs,rangeFilter'))
        ->assertJsonCount(2, 'props.runs')
        ->assertJsonPath('props.rangeFilter', '1y');
});

describe('week deep link', function (): void {
    it('narrows to exactly that week and reports it', function (): void {
        $user = User::factory()->create();
        // Week ending Sunday 2026-05-17 runs Mon 11th - Sun 17th.
        foreach ([['In week', '2026-05-13'], ['Also in week', '2026-05-17'], ['Next week', '2026-05-18'], ['Week before', '2026-05-10']] as [$name, $date]) {
            $activity = Activity::factory()->for($user)->analyzed()->create();
            ActivityDetail::factory()->for($activity)->create(['name' => $name, 'start_date_local' => "{$date} 06:00:00"]);
        }

        $this->actingAs($user)
            ->get('/history?week=2026-05-17', inertiaPartialHeaders($this->actingAs($user), '/history?week=2026-05-17', 'History', 'weekFilter,runs'))
            ->assertJsonPath('props.weekFilter', '2026-05-17')
            ->assertJsonCount(2, 'props.runs');
    });

    it('shows only that week recap snapshot', function (): void {
        $user = User::factory()->create();
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-17']);
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-24']);

        $this->actingAs($user)
            ->get('/history?week=2026-05-17', inertiaPartialHeaders($this->actingAs($user), '/history?week=2026-05-17', 'History', 'weeklySnapshots'))
            ->assertJsonCount(1, 'props.weeklySnapshots')
            ->assertJsonPath('props.weeklySnapshots.0.week_ending', fn (mixed $w): bool => is_string($w) && str_starts_with($w, '2026-05-17'));
    });

    it('says whether an empty week belongs to someone with other runs', function (bool $ranElsewhere): void {
        $user = User::factory()->create();
        if ($ranElsewhere) {
            $activity = Activity::factory()->for($user)->analyzed()->create();
            ActivityDetail::factory()->for($activity)->create(['start_date_local' => '2026-05-05 06:00:00']);
        }

        $this->actingAs($user)
            ->get('/history?week=2026-05-17')
            ->assertInertia(fn (Assert $page): Assert => $page->where('hasRunsElsewhere', $ranElsewhere));
    })->with([true, false]);

    // The head flag drives whether "Reread" regenerates in place; getting it
    // wrong on a stale deep link (an old weekly-recap notification, opened after
    // later weeks have closed) would expose a regenerate that actually targets a
    // different week server-side and desyncs the chain.
    it('does not mislabel the deep-linked week as chain head when a later week exists', function (): void {
        $user = User::factory()->create();
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-17', 'runs' => 3]);
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-24', 'runs' => 3]);

        $this->actingAs($user)
            ->get('/history?week=2026-05-17', inertiaPartialHeaders($this->actingAs($user), '/history?week=2026-05-17', 'History', 'weeklySnapshots'))
            ->assertJsonCount(1, 'props.weeklySnapshots')
            ->assertJsonPath('props.weeklySnapshots.0.is_chain_head', false);
    });
});

it('auto-widens the range and flags it when the newest run is outside the default window', function (): void {
    $user = User::factory()->create();
    $ancient = Activity::factory()->for($user)->analyzed()->create();
    // 200 days old: outside 8w (56d), 12w (84d) and 6m (182d); reaches into 1y.
    ActivityDetail::factory()->for($ancient)->create(['name' => 'Ancient', 'start_date_local' => Carbon::now()->subDays(200)]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'rangeFilter,rangeAutoWidened,runs'))
        ->assertSuccessful()
        ->assertJsonPath('props.rangeFilter', '1y')
        ->assertJsonPath('props.rangeAutoWidened', true)
        ->assertJsonCount(1, 'props.runs')
        ->assertJsonPath('props.runs.0.detail.name', 'Ancient');
});

it('ships only the two most recent run-bearing weeks and flags that older ones exist', function (): void {
    $user = User::factory()->create();
    foreach ([0, 7, 14, 21] as $weeksAgo) {
        $run = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($run)->create([
            'name' => "Week {$weeksAgo}",
            'start_date_local' => Carbon::now()->subDays($weeksAgo),
        ]);
    }

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'weeksShown,hasOlderWeeks,runs'))
        ->assertSuccessful()
        ->assertJsonPath('props.weeksShown', 2)
        ->assertJsonPath('props.hasOlderWeeks', true)
        ->assertJsonCount(2, 'props.runs');
});

it('returns only weekly snapshots inside the range', function (): void {
    $user = User::factory()->create();
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => Carbon::today()->toDateString(), 'distance_km' => 30.0]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => Carbon::today()->subDays(200)->toDateString(), 'distance_km' => 10.0]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'weeklySnapshots'))
        ->assertJsonCount(1, 'props.weeklySnapshots')
        ->assertJsonPath('props.weeklySnapshots.0.distance_km', 30)
        ->assertJsonMissingPath('props.weeklySnapshots.0.created_at')
        ->assertJsonMissingPath('props.weeklySnapshots.0.updated_at');
});

it('flags the in-progress week with is_current_week on each snapshot payload', function (): void {
    $user = User::factory()->create();
    $currentWeekEnding = Carbon::today()->endOfWeek(Carbon::SUNDAY)->startOfDay();
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $currentWeekEnding->toDateString()]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $currentWeekEnding->copy()->subWeek()->toDateString()]);

    // Ordered week_ending desc: the current week is first, the prior week second.
    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'weeklySnapshots'))
        ->assertJsonCount(2, 'props.weeklySnapshots')
        ->assertJsonPath('props.weeklySnapshots.0.is_current_week', true)
        ->assertJsonPath('props.weeklySnapshots.1.is_current_week', false);
});

it('paints the calendar shell with every heavy block deferred', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/history?view=calendar')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('History')
            ->where('activeView', 'calendar')
            ->has('monthLabel')
            ->missing('cells')
            ->missing('weeklySnapshots')
            ->missing('monthlyRecap')
            ->etc());
});

it('renders the Calendar page for the current month by default', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/history?view=calendar', inertiaPartialHeaders($this->actingAs($user), '/history?view=calendar', 'History', 'activeView,month,monthLabel,cells'))
        ->assertSuccessful()
        ->assertJsonPath('component', 'History')
        ->assertJsonPath('props.activeView', 'calendar')
        ->assertJsonPath('props.month', Carbon::today()->format('Y-m'))
        ->assertJsonStructure(['props' => ['monthLabel', 'cells']]);
});

it('ships the calendar grid its own weeks, and none outside it', function (): void {
    $user = User::factory()->create();
    // The Jan 2026 grid runs 2025-12-29 .. 2026-02-01, so the 2026-01-04 week
    // is inside it and the 2026-03-01 week is not.
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-01-04']);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-03-01']);

    $this->actingAs($user)
        ->get('/history?view=calendar&month=2026-01', inertiaPartialHeaders($this->actingAs($user), '/history?view=calendar&month=2026-01', 'History', 'weeklySnapshots'))
        ->assertSuccessful()
        ->assertJsonCount(1, 'props.weeklySnapshots')
        ->assertJsonPath('props.weeklySnapshots.0.week_ending', '2026-01-04');
});

it('honors ?month=YYYY-MM when valid', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/history?view=calendar&month=2026-01')
        ->assertInertia(fn (Assert $page) => $page->where('month', '2026-01'));
});

it('falls back to today\'s month when ?month is invalid or impossible', function (string $month): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get("/history?view=calendar&month={$month}")
        ->assertInertia(fn (Assert $page) => $page->where('month', Carbon::today()->format('Y-m')));
})->with([
    'not a month' => 'bogus',
    'matches the pattern but is no month' => '9999-99',
]);

it('exposes prev / next month strings for navigation', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/history?view=calendar&month=2026-05')
        ->assertInertia(fn (Assert $page) => $page
            ->where('prevMonth', '2026-04')
            ->where('nextMonth', '2026-06'));
});

it('stops at the current month', function (?string $month): void {
    $this->travelTo('2026-06-15 10:00:00');
    $user = User::factory()->create();

    $this->actingAs($user)->get('/history?view=calendar'.($month === null ? '' : "&month={$month}"))
        ->assertInertia(fn (Assert $page) => $page
            ->where('month', '2026-06')
            ->where('prevMonth', '2026-05')
            ->where('nextMonth', null));
})->with([
    'opened on it' => null,
    'asked for the month after it' => '2026-07',
    'asked for a far month' => '2030-01',
]);

it('passes the MonthlyRecap analysis for the viewed month as the monthlyRecap prop', function (): void {
    $user = User::factory()->create();
    Analysis::factory()->done('May was dense and you held the rhythm.')->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-05',
    ]);

    $this->actingAs($user)
        ->get('/history?view=calendar&month=2026-05', inertiaPartialHeaders($this->actingAs($user), '/history?view=calendar&month=2026-05', 'History', 'monthlyRecap'))
        ->assertJsonPath('props.monthlyRecap.status', 'done')
        ->assertJsonPath('props.monthlyRecap.content', 'May was dense and you held the rhythm.')
        ->assertJsonPath('props.monthlyRecap.type', AnalysisType::MonthlyRecap->value)
        ->assertJsonPath('props.monthlyRecap.discriminator', '2026-05');
});

it('only matches the recap row for the viewed month, not another month', function (): void {
    $user = User::factory()->create();
    Analysis::factory()->done('April story.')->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-04',
    ]);

    $this->actingAs($user)
        ->get('/history?view=calendar&month=2026-05', inertiaPartialHeaders($this->actingAs($user), '/history?view=calendar&month=2026-05', 'History', 'monthlyRecap'))
        ->assertJsonPath('props.monthlyRecap.status', 'pending')
        ->assertJsonPath('props.monthlyRecap.content', null)
        ->assertJsonPath('props.monthlyRecap.discriminator', '2026-05');
});

it('flags the latest completed month with a run as the chain head', function (): void {
    Carbon::setTestNow('2026-06-17');
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::create(2026, 5, 20),
    ]);

    $this->actingAs($user)
        ->get('/history?view=calendar&month=2026-05', inertiaPartialHeaders($this->actingAs($user), '/history?view=calendar&month=2026-05', 'History', 'monthlyRecap'))
        ->assertJsonPath('props.monthlyRecap.is_chain_head', true);

    $this->actingAs($user)
        ->get('/history?view=calendar&month=2026-04', inertiaPartialHeaders($this->actingAs($user), '/history?view=calendar&month=2026-04', 'History', 'monthlyRecap'))
        ->assertJsonPath('props.monthlyRecap.is_chain_head', false);
});

it('never flags the current (in-progress) month as the chain head', function (): void {
    Carbon::setTestNow('2026-06-17');
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::create(2026, 6, 5),
    ]);

    $this->actingAs($user)
        ->get('/history?view=calendar&month=2026-06', inertiaPartialHeaders($this->actingAs($user), '/history?view=calendar&month=2026-06', 'History', 'monthlyRecap'))
        ->assertJsonPath('props.monthlyRecap.is_chain_head', false);
});

it('does not resolve the run payload on a partial reload that only wants snapshots', function (): void {
    $user = User::factory()->create();
    $run = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($run)->create(['start_date_local' => Carbon::now()]);
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => Carbon::today()->endOfWeek(Carbon::SUNDAY)->startOfDay(),
    ]);

    $headers = snapshotOnlyHeaders($this->actingAs($user));

    // Asserted against the raw JSON rather than assertInertia(): that helper
    // reads the page object out of `viewData('page')`, which only exists on the
    // HTML response. A partial reload returns bare JSON and would always fail
    // its validity check.
    $response = $this->actingAs($user)->get('/history', $headers)->assertSuccessful();

    $response->assertJsonPath('component', 'History');
    $response->assertJsonCount(1, 'props.weeklySnapshots');
    $response->assertJsonMissingPath('props.runs');
});

it('runs no activity queries when only snapshots are requested', function (): void {
    $user = User::factory()->create();
    $run = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($run)->create(['start_date_local' => Carbon::now()]);

    $headers = snapshotOnlyHeaders($this->actingAs($user));

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->actingAs($user)->get('/history', $headers)->assertSuccessful();

    // `latestRunDaysAgo` and the week window still run — both are eager scalars
    // driving `rangeFilter` / `hasOlderWeeks` — so the assertion targets the
    // payload query the poll must not drag along: the run fetch.
    $runFetches = array_filter($queries, isRunFetch(...));

    expect($runFetches)->toBeEmpty();
});

it('still returns every deferred block once the shell asks for it', function (): void {
    $user = User::factory()->create();
    $run = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($run)->create(['start_date_local' => Carbon::now()]);

    $this->actingAs($user)
        ->get('/history', inertiaPartialHeaders($this->actingAs($user), '/history', 'History', 'runs,weeklySnapshots,hasOlderWeeks'))
        ->assertSuccessful()
        ->assertJsonCount(1, 'props.runs')
        ->assertJsonStructure(['props' => ['weeklySnapshots']])
        ->assertJsonPath('props.hasOlderWeeks', false);
});

/** The feed's paged run fetch, the only `activities` read ordered by id desc. */
function isRunFetch(string $sql): bool
{
    return str_contains($sql, 'from `activities`') && str_contains($sql, 'order by `id` desc');
}

/**
 * Partial-reload headers mimicking the analysis poller's
 * `router.reload({ only: ['weeklySnapshots'] })`.
 *
 * @param  TestCase  $actingAs  The authenticated test case.
 * @return array<string, string>
 */
function snapshotOnlyHeaders(TestCase $actingAs): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => inertiaVersionFor($actingAs, '/history'),
        'X-Inertia-Partial-Component' => 'History',
        'X-Inertia-Partial-Data' => 'weeklySnapshots',
    ];
}

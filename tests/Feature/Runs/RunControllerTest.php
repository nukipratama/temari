<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Jobs\Geo\ResolveActivityLocationJob;
use App\Models\Activity;
use App\Models\AI\Analysis;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\RunCard;
use App\Models\StoryLine;
use App\Models\User;
use App\Services\AI\AnalysisType;
use App\Services\AI\Narrators\NarrationContent;
use App\Services\Run\Metrics\PrBibResolver;
use App\Services\Run\Story\PastYouMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(RefreshDatabase::class);


it('shows a single run detail with Temari speech + run card', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'name' => 'Morning Run',
        'distance' => 10000,
        'moving_time' => 3600,
        'elapsed_time' => 3600,
        'stream_summary' => [
            'time_in_zone_pct' => ['Z2' => 60, 'Z3' => 30, 'Z4' => 10],
            'per_km' => [['km' => 1, 'pace' => '6:00', 'avg_hr' => 150]],
            'decoupling_pct' => 4.2,
        ],
    ]);
    $card = RunCard::factory()->for($activity)->create(['special_move' => 'Paru-paru Baja', 'rarity' => 'epic']);
    StoryLine::factory()->for($activity)->create([
        'user_id' => $user->id,
        'speech' => 'A solid run, iron lungs on show.',
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Runs/Show')
            ->where('detail.name', 'Morning Run')
            ->where('storyLine.speech', 'A solid run, iron lungs on show.')
            ->where('card.special_move', 'Paru-paru Baja')
            ->missing('card.flavor_analysis')
            ->where('card.edition', ['index' => 1, 'total' => 1])
            ->where('card.public_share_url', route('activities.show', ['activity' => $card->activity_id])));
});

it('prints the run speech headline as the share one-liner, its first sentence without one, and nothing before the speech', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create();
    RunCard::factory()->for($activity)->create();

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertInertia(fn (Assert $page) => $page->where('card.facts.flavor', null));

    $speech = Analysis::factory()->done(new NarrationContent('you did the easy day exactly the way it was written.', 'This was a plain 5 km. It held.')->toStored())->create([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'discriminator' => null,
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertInertia(fn (Assert $page) => $page->where('card.facts.flavor', 'you did the easy day exactly the way it was written.'));

    $speech->update(['content' => new NarrationContent(null, 'Another 10.5 km on the pile. File it and move on.')->toStored()]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertInertia(fn (Assert $page) => $page->where('card.facts.flavor', 'Another 10.5 km on the pile.'));
});

it('prints the run speech caption as the share one-liner when it has one, and keeps it off the run speech', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create();
    RunCard::factory()->for($activity)->create();
    Analysis::factory()->done(new NarrationContent('the last two km paid for the first three.', 'This was a plain 5 km. It held.', [], '5 km this morning. The last two km were the slowest.')->toStored())->create([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'discriminator' => null,
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('card.facts.flavor', '5 km this morning. The last two km were the slowest.')
            ->where('speechAnalysis.title', 'the last two km paid for the first three.')
            ->where('speechAnalysis.content', 'This was a plain 5 km. It held.')
            ->missing('speechAnalysis.caption'));
});

it('sends the run page only the activity and detail fields it renders', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => '2026-03-01 06:30:00',
        'start_lat' => -6.2,
        'start_lng' => 106.8,
        'calories' => 640,
        'laps' => [['lap_index' => 1, 'distance' => 1000, 'elapsed_time' => 360]],
        'splits_metric' => [['split' => 1, 'distance' => 1000, 'elapsed_time' => 360]],
        'stream_summary' => [
            'per_km' => [['km' => 1, 'pace' => '6:00', 'avg_hr' => 150, 'distance_m' => 1000, 'elapsed_sec' => 360]],
            'steady_effort_hr_drift_bpm' => 3.1,
            'drift_metric_version' => 2,
        ],
    ]);
    RunCard::factory()->for($activity)->create();
    StoryLine::factory()->for($activity)->create(['user_id' => $user->id]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('activity.id', $activity->id)
            ->has('activity.analyzed_at')
            ->missing('activity.detail')
            ->missing('activity.run_card')
            ->missing('activity.fetched_at')
            ->missing('activity.created_at')
            ->where('detail.start_date_local', '2026-03-01T06:30:00')
            ->where('detail.stream_summary.per_km.0.pace', '6:00')
            ->missing('detail.start_lat')
            ->missing('detail.start_lng')
            ->missing('detail.calories')
            ->missing('detail.laps')
            ->missing('detail.splits_metric')
            ->missing('detail.created_at')
            ->missing('detail.stream_summary.per_km.0.distance_m')
            ->missing('detail.stream_summary.per_km.0.elapsed_sec')
            ->missing('detail.stream_summary.steady_effort_hr_drift_bpm')
            ->missing('detail.stream_summary.drift_metric_version')
            ->has('storyLine.speech')
            ->missing('storyLine.created_at')
            ->missing('storyLine.updated_at'));
});

it('ships the run\'s feels-like, dew point and peak temperature, null where not sampled', function (?int $max, ?int $dew, ?int $feels): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'weather_temp_c' => 29,
        'weather_temp_max_c' => $max,
        'weather_dew_point_c' => $dew,
        'weather_apparent_temp_c' => $feels,
    ]);
    RunCard::factory()->for($activity)->create();

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('detail.weather_temp_c', 29)
            ->where('detail.weather_temp_max_c', $max)
            ->where('detail.weather_dew_point_c', $dew)
            ->where('detail.weather_apparent_temp_c', $feels));
})->with([
    'sampled over the run' => [33, 23, 34],
    'read before window sampling' => [null, null, null],
]);

it('404s when the activity has not been analyzed yet', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();

    $this->actingAs($user)->get("/activities/{$activity->id}")->assertNotFound();
});

/**
 * `useAnalysisTrigger` reloads this page every 3-15s for up to 30 ticks while
 * the run insights generate. The job's `ShouldBeUnique` lock only spans the
 * queued-or-running window, and a transient Nominatim miss deliberately leaves
 * `location_resolved_at` null, so each finished-but-unresolved attempt freed the
 * lock for the next tick to re-queue against a rate-limited public endpoint.
 *
 * `releaseUniqueJobLocks()` is what makes this honest: without it the fake holds
 * the unique lock forever and the test would pass with no guard at all.
 */
it('dispatches a ResolveActivityLocationJob for a run with coords but no resolved_at, and does not re-dispatch it on every poll tick', function (): void {
    $queue = Queue::fake();
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_lat' => -6.24,
        'start_lng' => 106.81,
        'location_resolved_at' => null,
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")->assertSuccessful();

    Queue::assertPushed(ResolveActivityLocationJob::class, 1);

    foreach (range(1, 2) as $ignored) {
        $queue->releaseUniqueJobLocks();
        $this->actingAs($user)->get("/activities/{$activity->id}")->assertSuccessful();
    }
    $queue->releaseUniqueJobLocks();

    Queue::assertPushed(ResolveActivityLocationJob::class, 1);
});

it('dispatches for a different run while another run holds the guard', function (): void {
    $queue = Queue::fake();
    $user = User::factory()->create();

    $activities = collect(range(1, 2))->map(function () use ($user): Activity {
        $activity = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_lat' => -6.24,
            'start_lng' => 106.81,
            'location_resolved_at' => null,
        ]);

        return $activity;
    });

    foreach ($activities as $activity) {
        $this->actingAs($user)->get("/activities/{$activity->id}")->assertSuccessful();
        $queue->releaseUniqueJobLocks();
    }

    Queue::assertPushed(ResolveActivityLocationJob::class, 2);
});

it('does not dispatch a ResolveActivityLocationJob for a run already resolved or without coords', function (array $location): void {
    Queue::fake();
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create($location);

    $this->actingAs($user)->get("/activities/{$activity->id}")->assertSuccessful();

    Queue::assertNotPushed(ResolveActivityLocationJob::class);
})->with([
    'already resolved' => [['start_lat' => -6.24, 'start_lng' => 106.81, 'location_name' => 'Jakarta', 'location_resolved_at' => now()]],
    'no coords' => [['start_lat' => null, 'start_lng' => null]],
]);

/**
 * The story + run-insight props are the whole reload set of the detail page's
 * poll (`DEFAULT_RELOAD_PROPS` in resources/js/components/run/RunLenses.tsx),
 * and it ticks every 3-15s for up to 30 attempts while narration generates.
 * Behind closures, Inertia skips the past-you match, the relative-effort
 * baseline, the card payload and the story-line query for props it never asked for.
 */
it('does not run the past-you match or the relative-effort baseline on an insight-only partial reload', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);
    RunCard::factory()->for($activity)->create();

    // Built before the mocks: the helper loads the real page to read the asset
    // version, which legitimately invokes both collaborators.
    $headers = insightOnlyHeaders($this->actingAs($user), $activity->id);

    $this->mock(PastYouMatcher::class, fn ($mock) => $mock->shouldNotReceive('findMatchContext'));

    $response = $this->actingAs($user)->get("/activities/{$activity->id}", $headers)->assertSuccessful();

    $response->assertJsonPath('component', 'Runs/Show');
    $response->assertJsonPath('props.speechAnalysis.type', AnalysisType::PostRunSpeech->value);
    $response->assertJsonPath('props.runInsight.type', AnalysisType::RunInsight->value);
    foreach (['pastYou', 'card', 'storyLine', 'moodFallback', 'isChainHead', 'detail'] as $skipped) {
        $response->assertJsonMissingPath("props.{$skipped}");
    }
});

it('hands the merged speech its claims beside the headline and body, and an old speech none', function (string $content, ?string $title, string $body, ?array $claims): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);
    Analysis::factory()->done($content)->create([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'discriminator' => null,
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('speechAnalysis.title', $title)
            ->where('speechAnalysis.content', $body)
            ->where('speechAnalysis.claims', $claims)
            ->where('runInsight.status', 'pending'));
})->with([
    'a merged speech' => [
        '{"title":"the hills won","body":"Body.","claims":[{"anchor":"split:2","text":"Km 2 climbed.","value":"6:40/km","delta":null}]}',
        'the hills won',
        'Body.',
        [['anchor' => 'split:2', 'text' => 'Km 2 climbed.', 'value' => '6:40/km', 'delta' => null]],
    ],
    'an old plain speech' => ['A quiet morning.', null, 'A quiet morning.', null],
]);

it('stamps the viewed run\'s own effort onto detail and its share card on a full load', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::today(),
    ]);
    RunCard::factory()->for($activity)->create();
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Easy,
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('detail.effort', 'easy')
            ->where('card.facts.effort', 'easy'));
});

/**
 * Regression for the prod bug where consolidating
 * RunInsightTechnical/Splits/Zones into one RunInsight case shipped without a
 * cleanup migration for the pre-consolidation rows: those retired-type rows
 * survive under their old string values, which the AnalysisType enum cast
 * throws a ValueError on the moment it is hydrated and read.
 */
it('renders the run detail page past orphaned pre-consolidation RunInsight rows', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);

    foreach (['run_insight_technical', 'run_insight_splits', 'run_insight_zones'] as $retiredType) {
        DB::table('ai_analyses')->insert([
            'subject_type' => Activity::class,
            'subject_id' => $activity->id,
            'analysis_type' => $retiredType,
            'discriminator' => null,
            'status' => 'done',
            'content' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Runs/Show')
            ->where('runInsight.type', AnalysisType::RunInsight->value)
            ->where('runInsight.status', 'pending'));
});

it('still resolves the card payload on the card-only partial reload', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);
    RunCard::factory()->for($activity)->create(['special_move' => 'Paru-paru Baja']);

    $headers = insightOnlyHeaders($this->actingAs($user), $activity->id);
    $headers['X-Inertia-Partial-Data'] = 'card';

    $response = $this->actingAs($user)->get("/activities/{$activity->id}", $headers)->assertSuccessful();

    $response->assertJsonPath('props.card.special_move', 'Paru-paru Baja');
    $response->assertJsonPath('props.card.edition', ['index' => 1, 'total' => 1]);
});

it('still runs the past-you match and the relative-effort baseline on a full run-detail load', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);

    $this->mock(PastYouMatcher::class, fn ($mock) => $mock->shouldReceive('findMatchContext')->once()->andReturn(null));

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Runs/Show')
            ->where('pastYou', null));
});

it('carries the viewed run\'s effort on the past-you match', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'distance' => 10_000,
        'moving_time' => 3_600,
        'elapsed_time' => 3_600,
        'start_date_local' => Carbon::today(),
        'total_elevation_gain' => 20,
        'weather_temp_c' => 25,
    ]);
    $past = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($past)->create([
        'distance' => 10_000,
        'moving_time' => 3_600,
        'elapsed_time' => 3_600,
        'start_date_local' => Carbon::today()->subDays(30),
        'total_elevation_gain' => 20,
        'weather_temp_c' => 25,
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Easy,
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('pastYou.effort', 'easy'));
});

it('compares the run with an earlier one on the same route', function (): void {
    $user = User::factory()->create();
    [$past, $activity] = array_map(static function (int $daysAgo) use ($user): Activity {
        $run = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($run)->create([
            'distance' => 5_000,
            'elapsed_time' => 2_100,
            'start_date_local' => Carbon::today()->subDays($daysAgo),
            'total_elevation_gain' => 20,
            'weather_temp_c' => 25,
        ]);

        return $run;
    }, [7, 0]);
    DB::table('route_matches')->insert(['activity_id' => $activity->id, 'earlier_activity_id' => $past->id]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('sameRoute.visit', 2)
            ->where('sameRoute.latest.activity_id', $past->id));
    $this->actingAs($user)->get("/activities/{$past->id}")
        ->assertInertia(fn (Assert $page) => $page->where('sameRoute', null));
});

it('builds the km-by-km duel once both runs have splits', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'distance' => 2_000,
        'moving_time' => 490,
        'elapsed_time' => 490,
        'start_date_local' => Carbon::today(),
        'total_elevation_gain' => 20,
        'weather_temp_c' => 25,
        'splits_metric' => [
            ['split' => 1, 'distance' => 1000.0, 'elapsed_time' => 240.0],
            ['split' => 2, 'distance' => 1000.0, 'elapsed_time' => 250.0],
        ],
    ]);
    $past = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($past)->create([
        'distance' => 2_000,
        'moving_time' => 487,
        'elapsed_time' => 487,
        'start_date_local' => Carbon::today()->subDays(30),
        'total_elevation_gain' => 20,
        'weather_temp_c' => 25,
        'splits_metric' => [
            ['split' => 1, 'distance' => 1000.0, 'elapsed_time' => 246.0],
            ['split' => 2, 'distance' => 1000.0, 'elapsed_time' => 241.0],
        ],
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Easy,
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('pastYou.duel.compared_km', 2)
            ->where('pastYou.duel.net_gap_sec', 3));
});

it('hands the viewed run and its detail to the bib resolver and ships what it returns', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    $detail = ActivityDetail::factory()->for($activity)->create();
    $bib = ['label' => '10K', 'value_sec' => 2400, 'distance_m' => null, 'record_key' => '10km', 'animate' => true];
    $this->mock(PrBibResolver::class)
        ->shouldReceive('resolve')
        ->once()
        ->withArgs(fn (Activity $resolved, ActivityDetail $resolvedDetail): bool => $resolved->is($activity) && $resolvedDetail->is($detail))
        ->andReturn($bib);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->where('prBib', $bib));
});

it('runs no story-line queries when only the run insights are requested', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::now()]);
    RunCard::factory()->for($activity)->create();
    StoryLine::factory()->for($activity)->create(['kind' => StoryLine::KIND_POST_RUN]);

    $headers = insightOnlyHeaders($this->actingAs($user), $activity->id);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->actingAs($user)->get("/activities/{$activity->id}")->assertSuccessful();
    $fullLoad = $queries;

    $queries = [];
    $this->actingAs($user)->get("/activities/{$activity->id}", $headers)->assertSuccessful();
    $partialReload = $queries;

    // `storyLine` and `moodFallback` are the only readers of story_lines on this
    // page, and neither is in the poll's reload set.
    $storyLineReads = array_filter($partialReload, fn (string $sql): bool => str_contains($sql, '`story_lines`'));

    expect($storyLineReads)->toBeEmpty()
        ->and(count($partialReload))->toBeLessThan(count($fullLoad));
});


/**
 * Partial-reload headers mimicking the run-detail poller's
 * `router.reload({ only: [...the insight props] })`.
 *
 * @param  TestCase  $actingAs  The authenticated test case.
 * @return array<string, string>
 */
function insightOnlyHeaders(TestCase $actingAs, int $activityId): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => inertiaVersionFor($actingAs, "/activities/{$activityId}"),
        'X-Inertia-Partial-Component' => 'Runs/Show',
        'X-Inertia-Partial-Data' => 'speechAnalysis,runInsight',
    ];
}

it('ships the stored effort score on any run, with or without heart rate', function (): void {
    Carbon::setTestNow('2026-10-06 08:00:00');
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => '2026-08-01 06:00:00', 'has_heartrate' => true, 'perceived_effort' => 7]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('detail.perceived_effort', 7)
            ->missing('perceivedEffort'));

    Carbon::setTestNow();
});

it('ships the hard minutes the run spent', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'stream_summary' => [
            'time_in_zone_min' => ['Z2' => 10, 'Z3' => 31.5],
            'high_hr_sec_by_gap_pace' => [1200 => 1890],
            'per_km' => [['km' => 1, 'pace' => '7:00', 'elapsed_sec' => 420, 'high_hr_sec_by_gap_pace' => [1200 => 300]]],
        ],
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('hardMinutes.hr_only_minutes', 31.5)
            ->missing('hardMinutes.cap_minutes')
            ->where('hardMinutes.per_km.0.km', 1)
            ->missing('detail.stream_summary.per_km.0.high_hr_sec_by_gap_pace'));
});

it('ships the pacing review on a race-day run and none on an ordinary day', function (string $raceDate, bool $reviewed): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create([
        'race_date' => $raceDate,
        'distance_m' => 5_000,
        'goal_time_sec' => 1_500,
        'pacing_position' => 0,
    ]);
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => '2026-11-15 08:00:00',
        'distance' => 5_000,
        'stream_summary' => ['per_km' => array_map(
            fn (int $km): array => ['km' => $km, 'pace' => '4:55', 'elapsed_sec' => 295, 'distance_m' => 1000],
            [1, 2, 3, 4, 5],
        )],
    ]);

    $this->actingAs($user)->get("/activities/{$activity->id}")
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $reviewed
            ? $page
                ->where('pacingReview.position', 0)
                ->where('pacingReview.splits.0', ['km' => 1, 'distance_m' => 1000, 'planned_sec' => 300, 'actual_sec' => 295])
                ->has('pacingReview.splits', 5)
            : $page->where('pacingReview', null));
})->with([
    'race day' => ['2026-11-15', true],
    'ordinary day' => ['2026-11-16', false],
]);

it('keeps another athlete\'s run, and its pacing review, off the page', function (): void {
    $owner = User::factory()->create();
    RaceGoal::factory()->for($owner)->create(['race_date' => '2026-11-15', 'distance_m' => 5_000, 'goal_time_sec' => 1_500]);
    $activity = Activity::factory()->for($owner)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => '2026-11-15 08:00:00',
        'distance' => 5_000,
        'stream_summary' => ['per_km' => [['km' => 1, 'pace' => '4:55', 'elapsed_sec' => 295, 'distance_m' => 1000]]],
    ]);

    $this->actingAs(User::factory()->create())->get("/activities/{$activity->id}")->assertNotFound();
});

<?php

declare(strict_types=1);

use App\Services\Strava\StravaClient;
use App\Models\RunCard;
use App\Enums\IngestState;
use App\Enums\PerformanceEvidenceKind;
use App\Models\PerformanceEvidence;
use App\Actions\AI\SettleEarlyNarrationAction;
use App\Models\RunnerProfile;
use App\Models\StoryLine;
use App\Models\PersonalRecord;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\ActivityStream;
use App\Models\AI\Analysis;
use App\Models\StravaConnection;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Events\ActivityIngested;
use App\Jobs\Geo\ResolveActivityLocationJob;
use App\Jobs\Run\MatchRouteJob;
use App\Actions\Gamification\DetectActivityMilestonesAction;
use App\Actions\Run\Story\RecomputeCardClaimsAction;
use App\Jobs\AI\AnalyzeBriefingMascotVoiceJob;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\Run\Ingest\ActivityPipeline;
use App\Services\Run\Ingest\SummaryIngest;
use App\Services\Run\Metrics\PersonalRecords;
use App\Services\Run\Metrics\WeeklyAggregator;
use App\Services\Strava\Exceptions\StravaRateLimitedException;
use App\Services\Strava\Exceptions\StravaTokenRefreshTransientException;
use App\Services\Weather\OpenMeteoClient;
use App\Support\Config\AppConfig;
use App\Support\Config\AppConfigKey;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Pulse\Facades\Pulse;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Bus::fake();
});

function activityPipeline(): ActivityPipeline
{
    return app(ActivityPipeline::class);
}

function makeActivityWithConnection(): Activity
{
    // A freshly-synced stub is what the pipeline ingests; it stamps analyzed_at
    // on success and leaves it null on failure.
    $activity = Activity::factory()->stub()->create(['strava_external_id' => 999]);
    StravaConnection::factory()->for($activity->user)->create([
        'access_token' => 'tok',
        'token_expires_at' => Carbon::now()->addHours(2),
    ]);

    return $activity;
}

it('replaces a disproved record with the next-best run on resync', function (): void {
    $activity = makeActivityWithConnection();
    $activity->update(['analyzed_at' => now(), 'ingest_state' => IngestState::Detailed]);
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => '2026-05-10 06:30:00',
        'distance' => 5000,
    ]);
    PersonalRecord::factory()->for($activity->user)->create([
        'activity_id' => $activity->id,
        'category' => '5km',
        'value_sec' => 840,
    ]);
    $survivor = Activity::factory()->for($activity->user)->analyzed()->create();
    ActivityDetail::factory()->for($survivor)->create([
        'start_date_local' => '2026-05-01 06:30:00',
        'distance' => 5000,
        'stream_summary' => ['per_km' => array_map(fn (int $km): array => [
            'km' => $km, 'pace' => '5:00', 'elapsed_sec' => 300, 'distance_m' => 1000,
        ], range(1, 5))],
    ]);
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Corrected 5K', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => array_map(fn (int $km): array => [
                'split' => $km, 'distance' => 1000, 'moving_time' => 360, 'elapsed_time' => 360,
            ], range(1, 5)),
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);
    $milestones = $this->spy(DetectActivityMilestonesAction::class);
    $this->mock(SettleEarlyNarrationAction::class)->shouldReceive('__invoke')->once();

    app(ActivityPipeline::class)->ingest($activity);

    $record = PersonalRecord::query()->where('user_id', $activity->user_id)->where('category', '5km')->firstOrFail();
    expect($record->activity_id)->toBe($survivor->id)
        ->and($record->value_sec)->toBe(1500.0)
        ->and(RunCard::query()->where('activity_id', $activity->id)->value('pr_set'))->toBeFalse();
    $milestones->shouldHaveReceived('__invoke')->once()->withArgs(fn (Activity $run, ActivityDetail $detail, array $categories): bool => $run->is($activity) && $categories === []);
});

it('settles narration and dispatches ActivityIngested when the post-commit record walk throws', function (): void {
    Event::fake([ActivityIngested::class]);
    Exceptions::fake();
    $activity = makeActivityWithConnection();
    $activity->update(['analyzed_at' => now(), 'ingest_state' => IngestState::Detailed]);
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => '2026-05-10 06:30:00', 'distance' => 5000]);
    PersonalRecord::factory()->for($activity->user)->create(['activity_id' => $activity->id, 'category' => '5km', 'value_sec' => 840]);
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Corrected 5K', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => array_map(fn (int $km): array => [
                'split' => $km, 'distance' => 1000, 'moving_time' => 360, 'elapsed_time' => 360,
            ], range(1, 5)),
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);
    $walkLock = PersonalRecords::recordWalkLockKey($activity->user_id);
    DB::listen(static function (QueryExecuted $query) use ($walkLock): void {
        if (! Cache::lock($walkLock, 1)->get(static fn (): bool => true)) {
            throw new RuntimeException('Deadlock found when trying to get lock');
        }
    });
    $this->mock(SettleEarlyNarrationAction::class)->shouldReceive('__invoke')->once();

    activityPipeline()->ingest($activity);

    Event::assertDispatched(fn (ActivityIngested $event): bool => $event->activityId === $activity->id);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Deadlock found when trying to get lock');
    expect(RunCard::query()->where('activity_id', $activity->id)->exists())->toBeTrue();
});

it('keeps the cheap record detection path for a resynced run owning no record', function (): void {
    $activity = makeActivityWithConnection();
    $activity->update(['analyzed_at' => now(), 'ingest_state' => IngestState::Detailed]);
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => '2026-05-10 06:30:00']);
    $records = $this->mock(PersonalRecords::class);
    $records->shouldReceive('detectAndStore')->once()->withArgs(fn (Activity $run, ActivityDetail $detail): bool => $run->is($activity))->andReturn(['5km']);
    $records->shouldNotReceive('rebuildForUser');
    $this->mock(SettleEarlyNarrationAction::class)->shouldReceive('__invoke')->once();
    $this->mock(DetectActivityMilestonesAction::class)
        ->shouldReceive('__invoke')->once()->withArgs(fn (Activity $run, ActivityDetail $detail, array $categories): bool => $run->is($activity) && $categories === ['5km']);
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Resynced run', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    app(ActivityPipeline::class)->ingest($activity);
});

it('stores detail and streams on successful fetch', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Morning Run',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 10000.0,
            'moving_time' => 3600,
            'elapsed_time' => 3700,
            'average_speed' => 2.78,
            'total_elevation_gain' => 50.0,
            'has_heartrate' => true,
            'average_heartrate' => 152.4,
            'max_heartrate' => 175,
            'average_cadence' => 82.5,
            'calories' => 600.0,
            'splits_metric' => [['split' => 1]],
            'laps' => [['lap_index' => 1, 'distance' => 1000.0, 'elapsed_time' => 360, 'moving_time' => 360]],
            'map' => ['summary_polyline' => 'poly123'],
            'start_latlng' => [-6.2253, 106.8090],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
            'heartrate' => ['data' => [120, 140, 150]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    expect($detail->name)->toBe('Morning Run')
        ->and($detail->distance)->toEqualWithDelta(10000.0, 0.01)
        ->and($detail->summary_polyline)->toBe('poly123')
        ->and($detail->laps)->toEqual([['lap_index' => 1, 'distance' => 1000.0, 'elapsed_time' => 360, 'moving_time' => 360]])
        ->and($detail->start_lat)->toEqualWithDelta(-6.2253, 1e-5)
        ->and($detail->start_lng)->toEqualWithDelta(106.8090, 1e-5);

    $stream = nonNull(ActivityStream::query()->where('activity_id', $activity->id)->first());
    expect(data_get($stream, 'data.time.data'))->toBe([0, 60, 120]);

    expect(nonNull($activity->fresh())->analyzed_at)->not->toBeNull()
        ->and(nonNull($activity->fresh())->detail_fail_count)->toBe(0);
});

it('captures enrichment fields from the detail payload', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Race 10K',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 10000.0,
            'moving_time' => 3600,
            'elapsed_time' => 3600,
            'splits_metric' => [],
            'suffer_score' => 142,
            'workout_type' => 1,
            'elev_high' => 88.4,
            'elev_low' => 12.1,
            'device_name' => 'Garmin Forerunner 265',
            'average_watts' => 310.5,
            'max_speed' => 5.2,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    expect($detail->suffer_score)->toBe(142)
        ->and($detail->workout_type)->toBe(1)
        ->and($detail->elev_high)->toEqualWithDelta(88.4, 0.01)
        ->and($detail->elev_low)->toEqualWithDelta(12.1, 0.01)
        ->and($detail->device_name)->toBe('Garmin Forerunner 265')
        ->and($detail->average_watts)->toEqualWithDelta(310.5, 0.01)
        ->and($detail->max_speed)->toEqualWithDelta(5.2, 0.01);
});

it('leaves enrichment fields null when the detail payload omits them', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Treadmill Run',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000.0,
            'moving_time' => 1800,
            'elapsed_time' => 1800,
            'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    expect($detail->suffer_score)->toBeNull()
        ->and($detail->workout_type)->toBeNull()
        ->and($detail->elev_high)->toBeNull()
        ->and($detail->device_name)->toBeNull()
        ->and($detail->average_watts)->toBeNull()
        ->and($detail->max_speed)->toBeNull()
        ->and($detail->laps)->toBeNull();
});

it('requests the grade_smooth stream key', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'R', 'distance' => 5000]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), '/streams')
        && str_contains((string) $request->url(), 'grade_smooth'));
});

it('increments detail_fail_count on detail fetch failure', function (): void {
    $activity = makeActivityWithConnection();
    $activity->update(['detail_fail_count' => 2]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['error' => 'down'], 500),
    ]);

    activityPipeline()->ingest($activity);

    expect(nonNull($activity->fresh())->detail_fail_count)->toBe(3)
        ->and(nonNull($activity->fresh())->analyzed_at)->toBeNull();
});

it('marks analyzed_at after max attempts so we stop hammering Strava', function (): void {
    $activity = makeActivityWithConnection();
    $activity->update(['detail_fail_count' => 4]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['error' => 'down'], 500),
    ]);

    activityPipeline()->ingest($activity);

    expect(nonNull($activity->fresh())->detail_fail_count)->toBe(5)
        ->and(nonNull($activity->fresh())->analyzed_at)->not->toBeNull();
});

it('deletes a stub whose detail fetch hits a permanent 4xx, with no further retries', function (int $status): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['error' => 'Record Not Found'], $status),
    ]);

    activityPipeline()->ingest($activity);

    expect(Activity::query()->withStubs()->find($activity->id))->toBeNull();
})->with([404, 403]);

it('keeps an ingested run whose resync hits a permanent 4xx', function (): void {
    $activity = makeActivityWithConnection();
    $activity->update(['analyzed_at' => now(), 'ingest_state' => IngestState::Detailed]);
    ActivityDetail::factory()->for($activity)->create();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['error' => 'Record Not Found'], 404),
    ]);

    activityPipeline()->ingest($activity);

    expect(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeTrue();
});

it('keeps retrying on a 5xx detail (transient)', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['error' => 'down'], 503),
    ]);

    activityPipeline()->ingest($activity);

    // 5xx is transient: increment but leave analyzed_at null so we retry.
    expect(nonNull($activity->fresh())->detail_fail_count)->toBe(1)
        ->and(nonNull($activity->fresh())->analyzed_at)->toBeNull();
});

it('propagates a rate-limit exception so the job can re-queue with backoff', function (): void {
    $activity = makeActivityWithConnection();

    // Exhaust the shared 15-minute bucket (per client, not per athlete) so the
    // next client call throws before any HTTP.
    for ($i = 0; $i < 200; $i++) {
        RateLimiter::hit(StravaClient::rateLimitKey('15min'), 15 * 60);
    }
    Http::fake();

    expect(fn () => activityPipeline()->ingest($activity))
        ->toThrow(StravaRateLimitedException::class);

    // The rate-limited fetch must NOT count as a detail failure.
    expect(nonNull($activity->fresh())->detail_fail_count)->toBe(0)
        ->and(nonNull($activity->fresh())->analyzed_at)->toBeNull();
});

it('propagates a rate-limit exception from the streams fetch, with the detail already stored', function (): void {
    $activity = makeActivityWithConnection();

    // Leave exactly one call's worth of headroom in the shared bucket: the
    // detail fetch consumes it, so the streams fetch is the one that trips
    // the limit — the two calls share one client-wide counter.
    for ($i = 0; $i < 199; $i++) {
        RateLimiter::hit(StravaClient::rateLimitKey('15min'), 15 * 60);
    }
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'R', 'distance' => 5000]),
    ]);

    expect(fn () => activityPipeline()->ingest($activity))
        ->toThrow(StravaRateLimitedException::class);

    expect(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeTrue()
        ->and(nonNull($activity->fresh())->analyzed_at)->toBeNull();
});

it('propagates a connect failure from the streams fetch, with the detail already stored', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999/streams*' => Http::failedConnection(),
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'R', 'distance' => 5000]),
    ]);

    expect(fn () => activityPipeline()->ingest($activity))
        ->toThrow(ConnectionException::class);

    expect(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeTrue()
        ->and($activity->refresh()->analyzed_at)->toBeNull()
        ->and($activity->detail_fail_count)->toBe(0);
});

/** @param  Closure(): mixed  $duringStreams */
function ingestFiveKilometres(Activity $activity, Closure $duringStreams): ActivityDetail
{
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Full detail', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1650, 'elapsed_time' => 1650,
            'splits_metric' => array_map(static fn (int $km): array => [
                'split' => $km, 'distance' => 1000, 'moving_time' => 330, 'elapsed_time' => 330,
            ], range(1, 5)),
        ]),
        'strava.com/api/v3/activities/999/streams*' => function () use ($duringStreams): PromiseInterface {
            $duringStreams();

            return Http::response(steadyStream(1_650, 140)['data']);
        },
    ]);

    activityPipeline()->ingest($activity);

    return ActivityDetail::query()->where('activity_id', $activity->id)->firstOrFail();
}

it('keeps the full detail when a summary sync stores the same run while its streams are fetched', function (): void {
    $activity = makeActivityWithConnection();

    $stored = ingestFiveKilometres($activity, static fn (): int => app(SummaryIngest::class)->store($activity->user_id, [
        ['id' => 999, 'name' => 'Summary only', 'start_date_local' => '2026-05-10T06:30:00Z', 'distance' => 900, 'elapsed_time' => 1650],
    ]));

    expect($stored->name)->toBe('Full detail')
        ->and($stored->distance)->toBe(5000.0)
        ->and($stored->record_times)->toHaveKey('5km')
        ->and($stored->record_times)->toEqual(PersonalRecords::categoryValues($stored));
});

it('works out record times from the stored distance when it changes while the streams are fetched', function (): void {
    $activity = makeActivityWithConnection();

    $stored = ingestFiveKilometres($activity, static fn (): int => DB::table('activity_details')
        ->where('activity_id', $activity->id)->update(['distance' => 900, 'record_times' => null]));

    expect($stored->distance)->toBe(900.0)
        ->and($stored->stream_summary)->not->toBeNull()
        ->and($stored->record_times)->toEqual(PersonalRecords::categoryValues($stored));
});

it('drops a held recalibration result once new detail is stored, even when the streams fetch fails', function (): void {
    $activity = makeActivityWithConnection();
    DB::table('recalibrated_summaries')->insert(['activity_id' => $activity->id, 'zones_hash' => str_repeat('a', 32), 'created_at' => now()]);
    Http::fake([
        'strava.com/api/v3/activities/999/streams*' => Http::failedConnection(),
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'R', 'distance' => 5000]),
    ]);

    expect(fn () => activityPipeline()->ingest($activity))->toThrow(ConnectionException::class)
        ->and(DB::table('recalibrated_summaries')->exists())->toBeFalse();
});

it('drops a held result in the transaction that stores the new detail', function (): void {
    $activity = makeActivityWithConnection();
    Http::fake([
        'strava.com/api/v3/activities/999/streams*' => Http::response([], 404),
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'R', 'distance' => 5000]),
    ]);
    $outside = DB::transactionLevel();
    $levels = [];
    DB::listen(static function (QueryExecuted $query) use (&$levels): void {
        if (str_starts_with($query->sql, 'insert into `activity_details`') || str_starts_with($query->sql, 'delete from `recalibrated_summaries`')) {
            $levels[] = DB::transactionLevel();
        }
    });

    activityPipeline()->ingest($activity);

    expect($levels)->toHaveCount(2)
        ->and(min($levels ?: [0]))->toBeGreaterThan($outside);
});

it('drops a result held while the streams were being fetched', function (): void {
    $activity = makeActivityWithConnection();
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'R', 'distance' => 5000]),
        'strava.com/api/v3/activities/999/streams*' => function () use ($activity): PromiseInterface {
            DB::table('recalibrated_summaries')->insert(['activity_id' => $activity->id, 'zones_hash' => str_repeat('a', 32), 'created_at' => now()]);

            return Http::response(['time' => ['data' => [0, 60, 120]], 'heartrate' => ['data' => [120, 140, 150]]]);
        },
    ]);

    activityPipeline()->ingest($activity);

    expect(DB::table('recalibrated_summaries')->exists())->toBeFalse();
});

it('still stores detail when streams 404 (best-effort)', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'R', 'distance' => 5000]),
        'strava.com/api/v3/activities/999/streams*' => Http::response(['error' => 'gone'], 404),
    ]);

    activityPipeline()->ingest($activity);

    expect(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeTrue()
        ->and(ActivityStream::query()->where('activity_id', $activity->id)->exists())->toBeFalse()
        ->and(nonNull($activity->fresh())->analyzed_at)->not->toBeNull();
});

it('completes ingest for a zero-distance, zero-duration activity without fataling downstream', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Stationary blip',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 0,
            'moving_time' => 0,
            'elapsed_time' => 0,
            'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    expect(ActivityDetail::query()->where('activity_id', $activity->id)->value('distance'))->toBe(0.0)
        ->and(nonNull($activity->fresh())->analyzed_at)->not->toBeNull();
});

it('is idempotent — re-ingesting refreshes detail and clears fail count', function (): void {
    $activity = makeActivityWithConnection();
    ActivityDetail::factory()->for($activity)->create(['name' => 'old name']);
    $activity->update(['detail_fail_count' => 3]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['name' => 'fresh name', 'distance' => 5000]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    expect($detail->name)->toBe('fresh name')
        ->and(nonNull($activity->fresh())->detail_fail_count)->toBe(0);
});

it('no-ops ingest when the Strava kill-switch is off, leaving the stub pending', function (): void {
    $activity = makeActivityWithConnection();
    app(AppConfig::class)->set(AppConfigKey::StravaEnabled, false);
    Http::fake();

    activityPipeline()->ingest($activity);

    expect(nonNull($activity->fresh())->analyzed_at)->toBeNull()
        ->and(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('skips when user has no Strava connection', function (): void {
    $activity = Activity::factory()->create();
    Http::fake();

    activityPipeline()->ingest($activity);

    expect(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('treats non-array Strava detail as a fetch failure', function (): void {
    $activity = makeActivityWithConnection();
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response('"unexpected scalar"'),
    ]);

    activityPipeline()->ingest($activity);

    expect(nonNull($activity->fresh())->detail_fail_count)->toBe(1)
        ->and(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeFalse();
});

it('drops a non-run activity (ride) without minting a run', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Evening Ride',
            'sport_type' => 'Ride',
            'distance' => 20000,
        ]),
    ]);

    activityPipeline()->ingest($activity);

    // The stub is deleted outright — no detail, no card, no analyzed ghost.
    expect(Activity::withStubs()->find($activity->id))->toBeNull()
        ->and(ActivityDetail::query()->where('activity_id', $activity->id)->exists())->toBeFalse()
        ->and(RunCard::query()->where('activity_id', $activity->id)->exists())->toBeFalse();
    // Only the detail fetch fired; we bail before the streams call.
    Http::assertSentCount(1);
});

it('heals the records, week, narration and time-trial evidence of an ingested run re-typed to a ride on resync', function (): void {
    Event::fake([ActivityIngested::class]);
    $activity = makeActivityWithConnection();
    $user = $activity->user;
    nonNull($user->stravaConnection)->forceFill(['created_at' => now()->subMonths(3)])->save();
    $weekStart = now()->startOfWeek()->subWeek();
    $survivor = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($survivor)->create([
        'start_date_local' => $weekStart->copy()->setTime(6, 30),
        'distance' => 5000,
        'stream_summary' => ['per_km' => array_map(fn (int $km): array => [
            'km' => $km, 'pace' => '5:00', 'elapsed_sec' => 300, 'distance_m' => 1000,
        ], range(1, 5))],
    ]);
    $runPayload = [
        'name' => 'Morning Run', 'sport_type' => 'Run',
        'start_date_local' => $weekStart->copy()->addDays(2)->setTime(6, 30)->toDateTimeString(),
        'distance' => 5000, 'moving_time' => 1200, 'elapsed_time' => 1200,
        'splits_metric' => array_map(fn (int $km): array => [
            'split' => $km, 'distance' => 1000, 'moving_time' => 240, 'elapsed_time' => 240,
        ], range(1, 5)),
    ];
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::sequence()
            ->push($runPayload)
            ->push(['sport_type' => 'Ride'] + $runPayload),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    app(WeeklyAggregator::class)->rebuildFor($user);
    $weekEnding = $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();
    Analysis::factory()->create(['subject_type' => Activity::class, 'subject_id' => $activity->id, 'analysis_type' => AnalysisType::PostRunSpeech]);
    $test = runEvidence($user, $activity, PerformanceEvidenceKind::Test);
    expect(PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->value('activity_id'))->toBe($activity->id)
        ->and(WeeklySnapshot::query()->where('user_id', $user->id)->where('week_ending', $weekEnding)->value('runs'))->toBe(2);

    activityPipeline()->ingest(Activity::query()->withStubs()->findOrFail($activity->id));

    $record = PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->firstOrFail();
    expect(Activity::query()->withStubs()->find($activity->id))->toBeNull()
        ->and($record->activity_id)->toBe($survivor->id)
        ->and($record->value_sec)->toBe(1500.0)
        ->and(WeeklySnapshot::query()->where('user_id', $user->id)->where('week_ending', $weekEnding)->value('runs'))->toBe(1)
        ->and(Analysis::query()->where('subject_type', Activity::class)->where('subject_id', $activity->id)->exists())->toBeFalse()
        ->and(PerformanceEvidence::query()->whereKey($test->id)->exists())->toBeFalse();
});

it('fires the replay when a non-run upload empties the backlog, not just a successful ingest', function (): void {
    $activity = makeActivityWithConnection();
    $row = Analysis::factory()->done()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $activity->user_id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => Carbon::today()->toDateString(),
        'narrated_early_at' => Carbon::now(),
    ]);

    $this->mock(PersonalRecords::class)->shouldReceive('rebuildForUser')->once();
    $this->mock(RecomputeCardClaimsAction::class)->shouldReceive('__invoke')->once()
        ->andReturn(['cleared' => [], 'earned' => [], 'moods' => 0]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Evening Ride',
            'sport_type' => 'Ride',
            'distance' => 20000,
        ]),
    ]);

    activityPipeline()->ingest($activity);

    Bus::assertDispatched(AnalyzeBriefingMascotVoiceJob::class);
    expect(nonNull($row->fresh())->narrated_early_at)->toBeNull()
        ->and(nonNull($row->fresh())->status)->toBe(AnalysisStatus::Queued);
});

it('revokes the connection without burning detail_fail_count on a 401 (auth revoked)', function (): void {
    $activity = makeActivityWithConnection();
    // An already-ingested run (analyzed_at set) so markRevoked's stub purge leaves
    // it in place and we can assert the retry budget stayed untouched.
    $activity->update(['analyzed_at' => now(), 'detail_fail_count' => 0]);
    $connection = nonNull($activity->user->stravaConnection);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response(['error' => 'Authorization Error'], 401),
    ]);

    activityPipeline()->ingest($activity);

    expect(nonNull($connection->fresh())->isRevoked())->toBeTrue()
        ->and(nonNull($activity->fresh())->detail_fail_count)->toBe(0);
});

it('ignores a stale 401 after credentials change during the detail fetch', function (): void {
    $activity = makeActivityWithConnection();
    $connection = nonNull($activity->user->stravaConnection);
    $capturedVersion = $connection->credential_version;

    Http::fake(function () use ($connection, $capturedVersion) {
        $connection->update([
            'credential_version' => $capturedVersion + 1,
            'revoked_at' => null,
        ]);

        return Http::response(['error' => 'Authorization Error'], 401);
    });
    $pulseEntry = Mockery::mock();
    $pulseEntry->shouldReceive('count')->andReturnSelf();
    $pulseEntry->shouldReceive('sum')->andReturnSelf();
    Pulse::shouldReceive('record')->andReturn($pulseEntry)->zeroOrMoreTimes();

    activityPipeline()->ingest($activity);

    expect(nonNull($connection->fresh())->isRevoked())->toBeFalse()
        ->and(nonNull($activity->fresh())->detail_fail_count)->toBe(0)
        ->and(nonNull($activity->fresh())->analyzed_at)->toBeNull();
    /** @var MockInterface $pulseMock */
    $pulseMock = Pulse::getFacadeRoot();
    $pulseMock->shouldNotHaveReceived('record', ['strava_revoked', Mockery::any()]);
});

it('revokes on a permanent token refresh failure (rejected refresh token), budget untouched', function (): void {
    $activity = makeActivityWithConnection();
    $activity->update(['analyzed_at' => now(), 'detail_fail_count' => 0]);
    $connection = nonNull($activity->user->stravaConnection);
    $connection->update(['token_expires_at' => Carbon::now()->subMinute()]);

    Http::fake([
        'strava.com/oauth/token' => Http::response(stravaBadRequest('RefreshToken', 'refresh_token'), 400),
    ]);

    activityPipeline()->ingest($activity);

    expect(nonNull($connection->fresh())->isRevoked())->toBeTrue()
        ->and(nonNull($activity->fresh())->detail_fail_count)->toBe(0);
});

it('rethrows a transient token refresh blip so the job retries, without revoking or burning the budget', function (): void {
    $activity = makeActivityWithConnection();
    $connection = nonNull($activity->user->stravaConnection);
    $connection->update(['token_expires_at' => Carbon::now()->subMinute()]);

    Http::fake([
        'strava.com/oauth/token' => Http::response(['error' => 'server'], 500),
    ]);

    expect(fn () => activityPipeline()->ingest($activity))
        ->toThrow(StravaTokenRefreshTransientException::class);

    expect(nonNull($connection->fresh())->isRevoked())->toBeFalse()
        ->and(nonNull($activity->fresh())->detail_fail_count)->toBe(0);
});

it('rethrows a connect failure so the job retries, without burning the detail budget', function (): void {
    $activity = makeActivityWithConnection();
    $activity->update(['detail_fail_count' => 4]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::failedConnection(),
    ]);

    expect(fn () => activityPipeline()->ingest($activity))
        ->toThrow(ConnectionException::class);

    expect($activity->refresh()->detail_fail_count)->toBe(4)
        ->and($activity->analyzed_at)->toBeNull();
});

it('computes stream_summary + Edwards TRIMP from the streams blob', function (): void {
    $activity = makeActivityWithConnection();

    // 60 min: 30 min Z2 then 30 min Z3.
    $time = [];
    $hr = [];
    $velocity = [];
    for ($t = 0; $t <= 3600; $t += 60) {
        $time[] = $t;
        $hr[] = $t < 1800 ? 145 : 160;
        $velocity[] = 2.78;
    }

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Easy 10K',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 10000.0,
            'moving_time' => 3600,
            'elapsed_time' => 3600,
            'has_heartrate' => true,
            'splits_metric' => [],
            'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());

    // ~30min×2 + ~30min×3 = ~150 TRIMP.
    expect($detail->trimp_edwards)->toBeFloat()->toBeGreaterThan(100)->toBeLessThan(200);
    expect($detail->stream_summary)->toBeArray()
        ->and($detail->stream_summary)->toHaveKey('time_in_zone_min')
        ->and($detail->stream_summary)->toHaveKey('time_in_zone_pct');
});

it('writes weather columns from detail coords when streams omit lat/lng', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Morning Run',
            'start_date_local' => '2026-05-10 06:00:00',
            'start_latlng' => [-6.2253, 106.8090],
            'distance' => 5000,
            'moving_time' => 1800,
            'elapsed_time' => 1800,
            'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
        ]),
        'api.open-meteo.com/*' => Http::response([
            'hourly' => [
                'time' => ['2026-05-10T06:00'],
                'temperature_2m' => [27.5],
                'relative_humidity_2m' => [82],
                'precipitation' => [0],
            ],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    expect($detail->weather_temp_c)->toBe(28)
        ->and($detail->weather_humidity_pct)->toBe(82)
        ->and($detail->weather_rain_detected)->toBeFalse();
});

it('leaves weather columns null when Open-Meteo returns nothing', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Run', 'start_date_local' => '2026-05-10 06:00:00',
            'start_latlng' => [-6.2253, 106.8090],
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60]],
        ]),
        'api.open-meteo.com/*' => Http::response([], 500),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    expect($detail->weather_temp_c)->toBeNull();
});

it('does NOT fail ingest when the weather lookup throws (best-effort)', function (): void {
    $activity = makeActivityWithConnection();

    // A __PHP_Incomplete_Class return surfaces as a
    // TypeError. Weather must stay best-effort and never strand the activity.
    $this->mock(OpenMeteoClient::class)
        ->shouldReceive('fetchForActivity')
        ->andThrow(new TypeError('simulated incomplete-class weather return'));

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Run', 'start_date_local' => '2026-05-10 06:00:00',
            'start_latlng' => [-6.2253, 106.8090],
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60]],
        ]),
    ]);

    // Resolve the pipeline AFTER binding the throwing mock.
    app(ActivityPipeline::class)->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    expect(nonNull($activity->fresh())->analyzed_at)->not->toBeNull()
        ->and(nonNull($activity->fresh())->detail_fail_count)->toBe(0)
        ->and($detail->weather_temp_c)->toBeNull()
        ->and(RunCard::query()->where('activity_id', $activity->id)->exists())->toBeTrue();
});

it('produces a run card + post_run story line on a successful ingest', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Easy 5K',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000,
            'moving_time' => 1800,
            'elapsed_time' => 1800,
            'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
            'heartrate' => ['data' => [140, 145, 150]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    expect(RunCard::query()->where('activity_id', $activity->id)->exists())->toBeTrue()
        ->and(StoryLine::query()
            ->where('activity_id', $activity->id)
            ->where('kind', StoryLine::KIND_POST_RUN)
            ->exists())->toBeTrue();
});

it('computes stream_summary using the user\'s runner-profile zones', function (): void {
    $activity = makeActivityWithConnection();

    // A single sustained HR of 150 lands in Z3 under the profile's narrow bands
    // (Z2 138-150, Z3 150-160), but in Z2 under the config default. Asserting on
    // the zone the minutes land in proves which zone source was used.
    RunnerProfile::factory()->for($activity->user)->create([
        'hr_zones' => [
            'Z1' => ['lo' => 100, 'hi' => 138],
            'Z2' => ['lo' => 138, 'hi' => 150],
            'Z3' => ['lo' => 150, 'hi' => 160],
            'Z4' => ['lo' => 160, 'hi' => 175],
            'Z5' => ['lo' => 175, 'hi' => 999],
        ],
    ]);

    $time = [];
    $hr = [];
    for ($t = 0; $t <= 1800; $t += 60) {
        $time[] = $t;
        $hr[] = 152;
    }

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Z3 block', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = nonNull(ActivityDetail::query()->where('activity_id', $activity->id)->first());
    $minutes = arrayOf(nonNull($detail->stream_summary)['time_in_zone_min']);
    expect(($minutes['Z3'] ?? 0))->toBeGreaterThan(0)
        ->and(($minutes['Z2'] ?? 0))->toBe(0);
});

it('recomputeSummary refreshes a single activity from stored streams using current zones, with NO Strava HTTP', function (): void {
    // recomputeSummary is a post-ingest recalibration (e.g. after an HR zone
    // change), so the subject must already be analyzed — otherwise the forward
    // WeeklySnapshot rebuild below has nothing to write, per AnalyzedScope.
    $activity = makeActivityWithConnection();
    $activity->update(['analyzed_at' => now()]);

    $time = [];
    $hr = [];
    for ($t = 0; $t <= 1800; $t += 60) {
        $time[] = $t;
        $hr[] = 152;
    }

    // Profile A: 152 is Z2 (band 150-160 is Z3, but 138-152 here puts it on the
    // Z2 edge). We then change zones and expect a different distribution.
    $profile = RunnerProfile::factory()->for($activity->user)->create([
        'hr_zones' => [
            'Z1' => ['lo' => 100, 'hi' => 140],
            'Z2' => ['lo' => 140, 'hi' => 155],
            'Z3' => ['lo' => 155, 'hi' => 165],
            'Z4' => ['lo' => 165, 'hi' => 175],
            'Z5' => ['lo' => 175, 'hi' => 999],
        ],
    ]);

    $detail = ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-05-10 06:30:00'),
        'distance' => 5000,
        'moving_time' => 1800,
        'elapsed_time' => 1800,
        'splits_metric' => [],
    ]);
    ActivityStream::query()->create([
        'activity_id' => $activity->id,
        'data' => [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
        ],
    ]);

    // Recompute under the original zones: 152 lands in Z2.
    activityPipeline()->recomputeSummary($activity->refresh());
    $beforeMin = arrayOf(nonNull(nonNull($detail->fresh())->stream_summary)['time_in_zone_min']);
    expect(($beforeMin['Z2'] ?? 0))->toBeGreaterThan(0)
        ->and(($beforeMin['Z3'] ?? 0))->toBe(0);

    // Shift the band so 152 now lands in Z3, then recompute again.
    $profile->update([
        'hr_zones' => [
            'Z1' => ['lo' => 100, 'hi' => 140],
            'Z2' => ['lo' => 140, 'hi' => 150],
            'Z3' => ['lo' => 150, 'hi' => 165],
            'Z4' => ['lo' => 165, 'hi' => 175],
            'Z5' => ['lo' => 175, 'hi' => 999],
        ],
    ]);

    Http::fake();
    activityPipeline()->recomputeSummary($activity->refresh());

    $afterMin = arrayOf(nonNull(nonNull($detail->fresh())->stream_summary)['time_in_zone_min']);
    expect(($afterMin['Z3'] ?? 0))->toBeGreaterThan(0)
        ->and(($afterMin['Z2'] ?? 0))->toBe(0);

    // Forward-only: zero outbound Strava calls.
    Http::assertNothingSent();

    // Rebuilds the week snapshot forward.
    expect(WeeklySnapshot::query()->where('user_id', $activity->user_id)->exists())->toBeTrue();
});

it('recomputeSummary can skip the forward snapshot rebuild for batch callers', function (): void {
    $activity = makeActivityWithConnection();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-05-10 06:30:00'),
        'distance' => 5000,
        'moving_time' => 1800,
        'elapsed_time' => 1800,
    ]);
    ActivityStream::query()->create([
        'activity_id' => $activity->id,
        'data' => [
            'time' => ['data' => [0, 600, 1200, 1800]],
            'heartrate' => ['data' => [150, 152, 154, 156]],
        ],
    ]);

    Http::fake();
    activityPipeline()->recomputeSummary($activity->refresh(), rebuildAggregates: false);

    // The summary is still written; only the O(weeks-forward) rebuild is deferred
    // to the caller, which rolls the snapshots once at the end of its sweep.
    expect(nonNull(nonNull($activity->detail)->fresh())->stream_summary)->toBeArray()
        ->and(WeeklySnapshot::query()->where('user_id', $activity->user_id)->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('recomputeSummary is a no-op when the activity has no stored streams', function (): void {
    $activity = makeActivityWithConnection();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-05-10 06:30:00'),
        'stream_summary' => null,
    ]);

    Http::fake();
    activityPipeline()->recomputeSummary($activity->refresh());

    expect(nonNull(nonNull($activity->detail)->fresh())->stream_summary)->toBeNull();
    Http::assertNothingSent();
});

it('recomputeSummary keeps the stored summary when the stored streams are empty', function (): void {
    $activity = makeActivityWithConnection();
    $detail = ActivityDetail::factory()->for($activity)->create(['stream_summary' => ['stopped_time_sec' => 12]]);
    ActivityStream::query()->create(['activity_id' => $activity->id, 'data' => []]);

    activityPipeline()->recomputeSummary($activity->refresh());

    expect(nonNull($detail->fresh())->stream_summary)->toBe(['stopped_time_sec' => 12]);
});

it('rolls back analyzed_at and skips the cascade when the story layer throws', function (): void {
    $activity = makeActivityWithConnection();
    Event::fake([ActivityIngested::class]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Run', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800, 'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    // The last story step throws deterministically; card + story line already ran
    // inside the transaction, so the whole block (incl. analyzed_at) must roll back.
    $this->mock(DetectActivityMilestonesAction::class)
        ->shouldReceive('__invoke')->andThrow(new RuntimeException('boom'));

    expect(fn () => app(ActivityPipeline::class)->ingest($activity))
        ->toThrow(RuntimeException::class, 'boom');

    $stub = nonNull(Activity::withStubs()->find($activity->id));
    expect($stub->analyzed_at)->toBeNull()                                                  // re-drainable
        ->and(RunCard::query()->where('activity_id', $activity->id)->exists())->toBeFalse() // card rolled back
        ->and(StoryLine::query()->where('activity_id', $activity->id)->exists())->toBeFalse();
    Event::assertNotDispatched(ActivityIngested::class);
});

it('dispatches ResolveActivityLocationJob when the activity has start coords', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Morning Run',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000.0,
            'moving_time' => 1800,
            'elapsed_time' => 1800,
            'splits_metric' => [],
            'start_latlng' => [-6.2253, 106.8090],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = ActivityDetail::query()->where('activity_id', $activity->id)->firstOrFail();
    Bus::assertDispatched(fn (ResolveActivityLocationJob $job): bool => $job->activityDetailId === $detail->id);
});

it('queues the route match apart from the ingest itself', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Morning Run', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800, 'splits_metric' => [],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    Bus::assertDispatched(fn (MatchRouteJob $job): bool => $job->activityId === $activity->id);
});

it('does NOT dispatch ResolveActivityLocationJob when the activity has no coords', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Treadmill Run',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000.0,
            'moving_time' => 1800,
            'elapsed_time' => 1800,
            'splits_metric' => [],
            'start_latlng' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    Bus::assertNotDispatched(ResolveActivityLocationJob::class);
});

// Max HR only ever arrived from a Strava sync or a manual edit, so a stale value
// dragged every zone below it down: real data sat at max_hr 180 while the athlete
// had already hit 188, pushing easy runs into Z3 and the "all_out" badge onto 69%
// of runs. The athlete's own peak cannot be an underestimate.
it('raises a stale max HR to the observed peak and re-derives the zones', function (): void {
    $activity = makeActivityWithConnection();
    $profile = RunnerProfile::factory()->for($activity->user)->create([
        'max_hr' => 180,
        'resting_hr' => 55,
        'hr_zones' => ['Z5' => ['lo' => 175, 'hi' => 999]],
    ]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Hard effort', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 188, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
            'heartrate' => ['data' => [170, 180, 188]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $profile->refresh();
    expect($profile->max_hr)->toBe(188)
        ->and($profile->hr_zones['Z5']['lo'])->toBeGreaterThan(175);
});

/**
 * Reported from prod: the settings card read "Synced from Strava" over bands
 * the percentage model had produced. A backfill observed a peak above Strava's
 * stated max, and the reconciler re-derived every zone on top of the synced
 * ones without touching `source`.
 */
it('raises the max but keeps zones the athlete stated, when they came from Strava', function (): void {
    $activity = makeActivityWithConnection();
    $stravaZones = [
        'Z1' => ['lo' => 0, 'hi' => 137],
        'Z2' => ['lo' => 138, 'hi' => 153],
        'Z3' => ['lo' => 154, 'hi' => 167],
        'Z4' => ['lo' => 168, 'hi' => 175],
        'Z5' => ['lo' => 176, 'hi' => 999],
    ];
    $profile = RunnerProfile::factory()->for($activity->user)->create([
        'source' => 'strava',
        'max_hr' => 180,
        'resting_hr' => 55,
        'hr_zones' => $stravaZones,
    ]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Hard effort', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 188, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
            'heartrate' => ['data' => [170, 180, 188]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $profile->refresh();
    expect($profile->max_hr)->toBe(188)
        ->and($profile->hr_zones)->toEqual($stravaZones)
        ->and($profile->source)->toBe('strava');
});

it('keeps zones the athlete set by hand too', function (): void {
    $activity = makeActivityWithConnection();
    $manualZones = ['Z5' => ['lo' => 170, 'hi' => 999]];
    $profile = RunnerProfile::factory()->for($activity->user)->create([
        'source' => 'manual',
        'max_hr' => 180,
        'resting_hr' => 55,
        'hr_zones' => $manualZones,
    ]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Hard effort', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 188, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
            'heartrate' => ['data' => [170, 180, 188]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    expect($profile->refresh()->hr_zones)->toEqual($manualZones);
});

/**
 * `strava:hydrate-backlog` drains oldest-first, so the peak is frequently
 * already in the history rather than in the run being ingested. Reconciling
 * against the whole history makes the answer the same either way.
 */
it('reconciles against the whole history, not just the run being ingested', function (): void {
    $activity = makeActivityWithConnection();
    $profile = RunnerProfile::factory()->for($activity->user)->create([
        'source' => 'default',
        'max_hr' => 180,
        'resting_hr' => 55,
    ]);

    $earlier = Activity::factory()->for($activity->user)->create();
    ActivityDetail::factory()->for($earlier)->create(['max_heartrate' => 195]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Easy jog', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 150, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
            'heartrate' => ['data' => [140, 148, 150]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    expect($profile->refresh()->max_hr)->toBe(195);
});

it('leaves the profile alone when the run peaks below the stored max', function (): void {
    $activity = makeActivityWithConnection();
    $profile = RunnerProfile::factory()->for($activity->user)->create(['max_hr' => 190, 'resting_hr' => 55]);
    $zonesBefore = $profile->hr_zones;

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Easy', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 150, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60]],
            'heartrate' => ['data' => [145, 150]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $profile->refresh();
    expect($profile->max_hr)->toBe(190)
        ->and($profile->hr_zones)->toEqual($zonesBefore);
});

it('ignores an implausible HR spike so one bad strap reading cannot reshape the zones', function (): void {
    $activity = makeActivityWithConnection();
    $profile = RunnerProfile::factory()->for($activity->user)->create(['max_hr' => 180, 'resting_hr' => 55]);

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Interference', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 245, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60]],
            'heartrate' => ['data' => [150, 245]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    expect($profile->refresh()->max_hr)->toBe(180);
});

// A runner_profiles row only appears on a manual zone edit or a Strava sync that
// returns custom zones, so most athletes have none and run on the config default
// max HR. Keying the correction off the row would leave exactly those people --
// the ones on the least personalised ceiling -- permanently uncorrected.
it('creates a profile from the observed peak when the athlete has no runner profile', function (): void {
    $activity = makeActivityWithConnection();
    expect($activity->user->runnerProfile)->toBeNull();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Race', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 192, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60, 120]],
            'heartrate' => ['data' => [175, 185, 192]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    $profile = nonNull(nonNull($activity->user->fresh())->runnerProfile);
    expect($profile->max_hr)->toBe(192)
        ->and($profile->hr_zones['Z2']['lo'])->toBeGreaterThan(config()->integer('runner.hr_zones.Z2.lo'));
});

it('leaves the config default alone when a profile-less run stays under it', function (): void {
    $activity = makeActivityWithConnection();

    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Easy', 'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'has_heartrate' => true, 'max_heartrate' => 150, 'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([
            'time' => ['data' => [0, 60]],
            'heartrate' => ['data' => [145, 150]],
        ]),
    ]);

    activityPipeline()->ingest($activity);

    expect(nonNull($activity->user->fresh())->runnerProfile)->toBeNull();
});

it('clears a backfill phantom PR, and its mood, once the older faster run it never saw lands', function (): void {
    $older = makeActivityWithConnection();
    $newer = Activity::factory()->for($older->user)->analyzed()->create();
    $perKm = [];
    for ($k = 1; $k <= 5; $k++) {
        $perKm[] = ['km' => $k, 'pace' => '7:14', 'elapsed_sec' => 434, 'distance_m' => 1000];
    }
    ActivityDetail::factory()->for($newer)->create([
        'start_date_local' => Carbon::parse('2026-09-17 17:39:52'),
        'distance' => 5190,
        'stream_summary' => ['per_km' => $perKm],
    ]);
    RunCard::factory()->create(['activity_id' => $newer->id, 'pr_set' => true, 'special_move' => 'Personal Best']);
    StoryLine::factory()->create([
        'user_id' => $newer->user_id,
        'activity_id' => $newer->id,
        'kind' => StoryLine::KIND_POST_RUN,
        'mood' => 'blazing',
    ]);
    PersonalRecord::factory()->for($newer->user)->create(['category' => '5km', 'value_sec' => 2170.0, 'activity_id' => $newer->id]);

    $splits = [];
    for ($k = 1; $k <= 5; $k++) {
        $splits[] = ['split' => $k, 'distance' => 1000, 'moving_time' => 360, 'elapsed_time' => 360];
    }
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Tempo 5K',
            'start_date_local' => '2025-11-26 06:30:00',
            'distance' => 5000,
            'moving_time' => 1800,
            'elapsed_time' => 1800,
            'splits_metric' => $splits,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($older);

    $newerCard = RunCard::query()->where('activity_id', $newer->id)->firstOrFail();
    expect($newerCard->pr_set)->toBeFalse()
        ->and($newerCard->special_move)->not->toBe('Personal Best')
        ->and(StoryLine::query()->where('activity_id', $newer->id)->value('mood'))->not->toBe('blazing')
        ->and(RunCard::query()->where('activity_id', $older->id)->value('pr_set'))->toBeTrue();
});

it('clears a later run\'s PR claim when an older, faster run is ingested late, without the settle replay', function (): void {
    $this->mock(SettleEarlyNarrationAction::class)->shouldReceive('__invoke');
    $older = makeActivityWithConnection();
    $newer = Activity::factory()->for($older->user)->analyzed()->create();
    ActivityDetail::factory()->for($newer)->create([
        'start_date_local' => Carbon::parse('2026-09-17 17:39:52'),
        'distance' => 5000,
        'stream_summary' => ['per_km' => array_fill(0, 5, ['km' => 1, 'pace' => '7:14', 'elapsed_sec' => 434, 'distance_m' => 1000])],
    ]);
    app(PersonalRecords::class)->rebuildForUser($older->user);
    RunCard::factory()->create(['activity_id' => $newer->id, 'pr_set' => true]);
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Tempo 5K', 'start_date_local' => '2025-11-26 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => array_fill(0, 5, ['split' => 1, 'distance' => 1000, 'moving_time' => 360, 'elapsed_time' => 360]),
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($older);

    expect(RunCard::query()->where('activity_id', $newer->id)->value('pr_set'))->toBeFalse()
        ->and(RunCard::query()->where('activity_id', $older->id)->value('pr_set'))->toBeTrue();
});

it('lands each card\'s PR flag and mood correctly at ingest when hydrated oldest-first, no replay needed', function (): void {
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create([
        'access_token' => 'tok',
        'token_expires_at' => Carbon::now()->addHours(2),
    ]);
    $older = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 501]);
    $newer = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 502]);

    $fastSplits = [];
    $slowSplits = [];
    for ($k = 1; $k <= 5; $k++) {
        $fastSplits[] = ['split' => $k, 'distance' => 1000, 'moving_time' => 360, 'elapsed_time' => 360];
        $slowSplits[] = ['split' => $k, 'distance' => 1000, 'moving_time' => 434, 'elapsed_time' => 434];
    }

    Http::fake([
        'strava.com/api/v3/activities/501' => Http::response([
            'name' => 'Fast 5K', 'start_date_local' => '2025-11-26 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => $fastSplits, 'map' => null,
        ]),
        'strava.com/api/v3/activities/501/streams*' => Http::response([]),
        'strava.com/api/v3/activities/502' => Http::response([
            'name' => 'Easy 5K', 'start_date_local' => '2026-09-17 17:39:52',
            'distance' => 5000, 'moving_time' => 2170, 'elapsed_time' => 2170,
            'splits_metric' => $slowSplits, 'map' => null,
        ]),
        'strava.com/api/v3/activities/502/streams*' => Http::response([]),
    ]);

    // Oldest-first: the faster, earlier run lands first and genuinely sets the record.
    activityPipeline()->ingest($older);
    $olderCard = RunCard::query()->where('activity_id', $older->id)->firstOrFail();
    expect($olderCard->pr_set)->toBeTrue();

    // The slower, later run lands next with the record already known, so it is
    // judged correctly the moment it lands — no RecomputeCardClaimsAction needed.
    activityPipeline()->ingest($newer);
    $newerCard = RunCard::query()->where('activity_id', $newer->id)->firstOrFail();

    expect($newerCard->pr_set)->toBeFalse()
        ->and($newerCard->special_move)->not->toBe('Personal Best')
        ->and(StoryLine::query()->where('activity_id', $newer->id)->value('mood'))->not->toBe('blazing')
        ->and(nonNull($olderCard->fresh())->pr_set)->toBeTrue()
        ->and(ActivityDetail::query()->whereNotNull('whole_run_record_sec')->pluck('activity_id')->all())->toBe([$older->id]);
});

it('defers PR detection for a run hydrated ahead of its older history (the early pass), and restores it once the drain empties', function (): void {
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create([
        'access_token' => 'tok',
        'token_expires_at' => Carbon::now()->addHours(2),
    ]);
    // A plain backlog row: summary-only, with the date already known (as a
    // real backfill's SummaryIngest would leave it) but not yet detail-hydrated.
    $older = Activity::factory()->for($user)->summaryOnly()->create(['strava_external_id' => 601]);
    ActivityDetail::factory()->for($older)->create(['start_date_local' => '2025-11-26 06:30:00']);
    $recent = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 602]);

    $fastSplits = [];
    for ($k = 1; $k <= 5; $k++) {
        $fastSplits[] = ['split' => $k, 'distance' => 1000, 'moving_time' => 360, 'elapsed_time' => 360];
    }

    Http::fake([
        'strava.com/api/v3/activities/602' => Http::response([
            'name' => 'Fast 5K', 'start_date_local' => '2026-09-17 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => $fastSplits, 'map' => null,
        ]),
        'strava.com/api/v3/activities/602/streams*' => Http::response([]),
    ]);

    // recentFirst: the recent run hydrates while $older (dated well before it)
    // is still a plain summary-only stub, awaiting its own hydration.
    activityPipeline()->ingest($recent);

    expect(PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->exists())->toBeFalse()
        ->and(RunCard::query()->where('activity_id', $recent->id)->value('pr_set'))->toBeFalse()
        ->and(ActivityDetail::query()->where('activity_id', $recent->id)->value('whole_run_record_sec'))->toEqual(1_800.0);

    // The older run finishes hydrating: the drain empties, so
    // SettleEarlyNarrationAction rebuilds PRs and replays cards.
    Http::fake([
        'strava.com/api/v3/activities/601' => Http::response([
            'name' => 'Easy jog', 'start_date_local' => '2025-11-26 06:30:00',
            'distance' => 3000, 'moving_time' => 1200, 'elapsed_time' => 1200,
            'splits_metric' => [], 'map' => null,
        ]),
        'strava.com/api/v3/activities/601/streams*' => Http::response([]),
    ]);
    activityPipeline()->ingest($older);

    expect(PersonalRecord::query()
        ->where('user_id', $user->id)
        ->where('category', '5km')
        ->where('activity_id', $recent->id)
        ->exists())->toBeTrue()
        ->and(RunCard::query()->where('activity_id', $recent->id)->value('pr_set'))->toBeTrue();
});

it('fires the replay when the drain ends by give-up, not just success', function (): void {
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create([
        'access_token' => 'tok',
        'token_expires_at' => Carbon::now()->addHours(2),
    ]);
    // One attempt short of giving up: the next permanent failure crosses
    // Activity::MAX_DETAIL_FETCH_ATTEMPTS and removes it from the backlog.
    $older = Activity::factory()->for($user)->summaryOnly()->create(['strava_external_id' => 701, 'detail_fail_count' => 4]);
    ActivityDetail::factory()->for($older)->create(['start_date_local' => '2025-11-26 06:30:00']);
    $recent = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 702]);

    $fastSplits = [];
    for ($k = 1; $k <= 5; $k++) {
        $fastSplits[] = ['split' => $k, 'distance' => 1000, 'moving_time' => 360, 'elapsed_time' => 360];
    }

    Http::fake([
        'strava.com/api/v3/activities/702' => Http::response([
            'name' => 'Fast 5K', 'start_date_local' => '2026-09-17 06:30:00',
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
            'splits_metric' => $fastSplits, 'map' => null,
        ]),
        'strava.com/api/v3/activities/702/streams*' => Http::response([]),
    ]);
    activityPipeline()->ingest($recent);

    expect(PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->exists())->toBeFalse();

    // A permanent 404 on the final attempt: a give-up, not a success.
    Http::fake([
        'strava.com/api/v3/activities/701' => Http::response(['error' => 'gone'], 404),
    ]);
    activityPipeline()->ingest($older);

    expect(nonNull($older->fresh())->detail_fail_count)->toBe(5)
        ->and(nonNull($older->fresh())->analyzed_at)->not->toBeNull()
        ->and(PersonalRecord::query()
            ->where('user_id', $user->id)
            ->where('category', '5km')
            ->where('activity_id', $recent->id)
            ->exists())->toBeTrue();
});

it('drains 5+ runs recent-first then oldest-first, settling the replay exactly once with no mid-drain loop', function (): void {
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create([
        'access_token' => 'tok',
        'token_expires_at' => Carbon::now()->addHours(2),
    ]);

    $recent1 = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 801]);
    $recent2 = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 802]);
    $older1 = Activity::factory()->for($user)->summaryOnly()->create(['strava_external_id' => 803]);
    ActivityDetail::factory()->for($older1)->create(['start_date_local' => '2025-11-20 06:00:00']);
    $older2 = Activity::factory()->for($user)->summaryOnly()->create(['strava_external_id' => 804]);
    ActivityDetail::factory()->for($older2)->create(['start_date_local' => '2025-11-22 06:00:00']);
    $older3 = Activity::factory()->for($user)->summaryOnly()->create(['strava_external_id' => 805]);
    ActivityDetail::factory()->for($older3)->create(['start_date_local' => '2025-11-24 06:00:00']);

    $fakeDetail = function (int $id, string $date): void {
        Http::fake([
            "strava.com/api/v3/activities/{$id}" => Http::response([
                'name' => 'Run', 'start_date_local' => $date,
                'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800,
                'splits_metric' => [], 'map' => null,
            ]),
            "strava.com/api/v3/activities/{$id}/streams*" => Http::response([]),
        ]);
    };

    // rebuildForUser and the card recompute only ever run from
    // SettleEarlyNarrationAction, so Mockery's `once()` (it fails the test the
    // moment a second call happens) is the direct proof there is no mid-drain
    // re-billing loop across the 5 ingests.
    $personalRecords = $this->mock(PersonalRecords::class);
    $personalRecords->shouldReceive('detectAndStore')->andReturn([]);
    $personalRecords->shouldReceive('storeWholeRunRecords');
    $personalRecords->shouldReceive('rebuildForUser')->once();
    $this->mock(RecomputeCardClaimsAction::class)
        ->shouldReceive('__invoke')
        ->once()
        ->andReturn(['cleared' => [], 'earned' => [], 'moods' => 0]);

    $fakeDetail(801, '2026-09-17 06:30:00');
    activityPipeline()->ingest($recent1);
    $fakeDetail(802, '2026-09-18 06:30:00');
    activityPipeline()->ingest($recent2);

    expect(Analysis::query()->where('analysis_type', AnalysisType::TrendRead)->exists())->toBeFalse();

    $fakeDetail(803, '2025-11-20 06:00:00');
    activityPipeline()->ingest($older1);
    $fakeDetail(804, '2025-11-22 06:00:00');
    activityPipeline()->ingest($older2);

    expect(Analysis::query()->where('analysis_type', AnalysisType::TrendRead)->exists())->toBeFalse();

    $fakeDetail(805, '2025-11-24 06:00:00');
    activityPipeline()->ingest($older3);

    expect(Analysis::query()
        ->where('subject_id', $user->id)
        ->where('analysis_type', AnalysisType::TrendRead)
        ->pluck('discriminator')
        ->all())->toEqualCanonicalizing(AnalysisType::TREND_READ_RANGES);
});

it('maps every detail payload field onto the detail row', function (): void {
    $activity = makeActivityWithConnection();
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Full map',
            'start_date' => '2026-05-09T23:30:00Z',
            'start_date_local' => '2026-05-10 06:30:00',
            'distance' => 10120.5, 'moving_time' => 3300, 'elapsed_time' => 3400,
            'average_speed' => 3.07, 'max_speed' => 4.2,
            'total_elevation_gain' => 62.0, 'elev_high' => 88.1, 'elev_low' => 26.4,
            'has_heartrate' => true, 'average_heartrate' => 156.2, 'max_heartrate' => 178,
            'average_cadence' => 82.5, 'workout_type' => 2,
            'calories' => 600.0, 'suffer_score' => 90, 'device_name' => 'Watch', 'average_watts' => 250.5,
            'splits_metric' => [['split' => 1]], 'laps' => [['lap_index' => 1]],
            'map' => ['summary_polyline' => 'abc123'], 'start_latlng' => [-6.2, 106.8],
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([]),
    ]);

    activityPipeline()->ingest($activity);

    $detail = ActivityDetail::query()->where('activity_id', $activity->id)->firstOrFail();
    expect($detail->name)->toBe('Full map')
        ->and($detail->getRawOriginal('start_date_utc'))->toBe('2026-05-09 23:30:00')
        ->and($detail->start_date_local?->toDateTimeString())->toBe('2026-05-10 06:30:00')
        ->and($detail->distance)->toBe(10120.5)
        ->and($detail->moving_time)->toBe(3300)
        ->and($detail->elapsed_time)->toBe(3400)
        ->and($detail->average_speed)->toBe(3.07)
        ->and($detail->max_speed)->toBe(4.2)
        ->and($detail->total_elevation_gain)->toBe(62.0)
        ->and($detail->elev_high)->toBe(88.1)
        ->and($detail->elev_low)->toBe(26.4)
        ->and($detail->has_heartrate)->toBeTrue()
        ->and($detail->average_heartrate)->toBe(156.2)
        ->and($detail->max_heartrate)->toBe(178)
        ->and($detail->average_cadence)->toBe(82.5)
        ->and($detail->workout_type)->toBe(2)
        ->and($detail->calories)->toBe(600.0)
        ->and($detail->suffer_score)->toBe(90)
        ->and($detail->device_name)->toBe('Watch')
        ->and($detail->average_watts)->toBe(250.5)
        ->and($detail->splits_metric)->toBe([['split' => 1]])
        ->and($detail->laps)->toBe([['lap_index' => 1]])
        ->and($detail->summary_polyline)->toBe('abc123')
        ->and($detail->start_lat)->toBe(-6.2)
        ->and($detail->start_lng)->toBe(106.8);
});

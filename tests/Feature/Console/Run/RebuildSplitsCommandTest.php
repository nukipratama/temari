<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\ActivityStream;
use App\Models\PersonalRecord;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\Run\Ingest\ActivityPipeline;
use App\Services\Run\Metrics\HeartRateZones;
use App\Services\Run\Metrics\WeeklyAggregator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function rebuildSplitsUser(): User
{
    return User::factory()->create();
}

/**
 * @param  array<string, mixed>  $detailAttributes
 */
function rebuildSplitsRun(User $user, int $externalId, array $detailAttributes = []): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create([
        'strava_external_id' => $externalId,
    ]);
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-05-10 06:30:00'),
        'distance' => 5000.0,
        ...$detailAttributes,
    ]);

    return $activity;
}

/**
 * Five even kilometres at 400 s each: slow enough that any stale record standing
 * over it could only have come from the pre-backfill rules.
 *
 * @return array<string, mixed>
 */
function rebuildSplitsEvenSummary(): array
{
    return [
        'per_km' => array_map(
            fn (int $km): array => ['km' => $km, 'distance_m' => 1000.0, 'elapsed_sec' => 400.0],
            range(1, 5),
        ),
    ];
}

it('resets a stale crown instead of re-detecting over it', function (): void {
    $user = rebuildSplitsUser();
    // No stored streams, so pass 1 leaves this summary alone and the test asserts
    // pass 2's reset semantics on a known set of splits.
    $activity = rebuildSplitsRun($user, 111, ['stream_summary' => rebuildSplitsEvenSummary()]);

    // What the pre-backfill rules left behind: a 1 km crown nobody can now beat,
    // because every recomputed split is slower or equal.
    PersonalRecord::factory()->for($user)->create([
        'category' => '1km',
        'value_sec' => 300.0,
        'activity_id' => $activity->id,
    ]);

    $this->artisan('run:rebuild-splits')->assertSuccessful();

    $record = nonNull(PersonalRecord::query()->where('user_id', $user->id)->where('category', '1km')->first());
    expect((float) $record->value_sec)->toBe(400.0);
});

it('rebuilds weekly snapshots once per user, not once per activity', function (): void {
    $user = rebuildSplitsUser();
    foreach ([111, 222, 333] as $externalId) {
        $activity = rebuildSplitsRun($user, $externalId);
        ActivityStream::factory()->for($activity)->create();
    }

    $aggregator = Mockery::mock(WeeklyAggregator::class);
    $aggregator->shouldReceive('rebuildFor')->once()->andReturn(1);
    // The whole reason pass 1 opts out of recomputeSummary's forward rebuild:
    // per-activity it is O(weeks-forward), so quadratic over a full history.
    $aggregator->shouldNotReceive('rebuildForwardFrom');
    $this->app->instance(WeeklyAggregator::class, $aggregator);

    $this->artisan('run:rebuild-splits')
        ->expectsOutputToContain('Pass 1: recomputed 3 stream summary(ies)')
        ->assertSuccessful();
});

it('leaves another user untouched when scoped with --user', function (): void {
    $mine = rebuildSplitsUser();
    $theirs = rebuildSplitsUser();
    rebuildSplitsRun($mine, 111, ['stream_summary' => rebuildSplitsEvenSummary()]);
    rebuildSplitsRun($theirs, 222, ['stream_summary' => rebuildSplitsEvenSummary()]);

    $stale = PersonalRecord::factory()->for($theirs)->create([
        'category' => '1km',
        'value_sec' => 300.0,
    ]);

    $this->artisan('run:rebuild-splits', ['--user' => $mine->id])
        ->expectsOutputToContain('Pass 2: rebuilt records and weekly snapshots for 1 user(s)')
        ->assertSuccessful();

    expect((float) $stale->refresh()->value_sec)->toBe(300.0);
});

it('works a run out from streams an import stored after the batch was loaded', function (): void {
    $user = athleteWithStoredRuns(2);
    $activity = Activity::query()->where('user_id', $user->id)->orderByDesc('id')->firstOrFail();
    $replaced = false;
    DB::listen(static function (QueryExecuted $query) use ($activity, &$replaced): void {
        if (! $replaced && str_starts_with($query->sql, 'update `activity_details`')) {
            $replaced = true;
            ActivityStream::query()->where('activity_id', $activity->id)->firstOrFail()->update(steadyStream(1_200, 175));
        }
    });

    $this->artisan('run:rebuild-splits', ['--user' => $user->id])->assertSuccessful();

    $stored = ActivityDetail::query()->where('activity_id', $activity->id)->firstOrFail();
    $expected = app(ActivityPipeline::class)->summaryFor($user->refresh(), $stored, steadyStream(1_200, 175)['data']);
    expect($replaced)->toBeTrue()
        ->and($stored->trimp_edwards)->toEqual($expected['trimp_edwards'])
        ->and($stored->stream_summary)->toEqual($expected['stream_summary']);
});

it('works later runs out from zones the athlete saved after the batch was loaded', function (): void {
    $user = athleteWithStoredRuns(2);
    $activity = Activity::query()->where('user_id', $user->id)->orderByDesc('id')->firstOrFail();
    $zones = HeartRateZones::derive(150, 45);
    $saved = false;
    DB::listen(static function (QueryExecuted $query) use ($user, $zones, &$saved): void {
        if (! $saved && str_starts_with($query->sql, 'update `activity_details`')) {
            $saved = true;
            RunnerProfile::query()->where('user_id', $user->id)->firstOrFail()->update(['source' => 'manual', 'hr_zones' => $zones]);
        }
    });

    $this->artisan('run:rebuild-splits', ['--user' => $user->id])->assertSuccessful();

    $stored = ActivityDetail::query()->where('activity_id', $activity->id)->firstOrFail();
    $expected = app(ActivityPipeline::class)->summaryFor($user->refresh(), $stored, nonNull($activity->stream)->data);
    expect($saved)->toBeTrue()
        ->and($stored->trimp_edwards)->toEqual($expected['trimp_edwards'])
        ->and($stored->stream_summary)->toEqual($expected['stream_summary']);
});

it('keeps zones saved after the batch was loaded when a new peak raises the max heart rate', function (): void {
    $user = athleteWithStoredRuns(2);
    nonNull($user->runnerProfile)->update(['source' => 'observed']);
    $zones = HeartRateZones::derive(150, 45);
    $saved = false;
    DB::listen(static function (QueryExecuted $query) use ($user, $zones, &$saved): void {
        if (! $saved && str_starts_with($query->sql, 'update `activity_details`')) {
            $saved = true;
            RunnerProfile::query()->where('user_id', $user->id)->firstOrFail()->update(['source' => 'manual', 'hr_zones' => $zones]);
            DB::table('activity_details')->update(['max_heartrate' => 200]);
        }
    });

    $this->artisan('run:rebuild-splits', ['--user' => $user->id])->assertSuccessful();

    $profile = RunnerProfile::query()->where('user_id', $user->id)->firstOrFail();
    expect($saved)->toBeTrue()
        ->and($profile->max_hr)->toBe(200)
        ->and($profile->hr_zones)->toEqual($zones);
});

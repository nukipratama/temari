<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\RunnerProfile;
use App\Services\Run\Ingest\ActivityPipeline;
use App\Services\Run\Metrics\HeartRateZones;
use App\Services\Run\Metrics\PersonalRecords;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

uses(DatabaseTruncation::class);

it('stores a summary and times that match a distance another connection is changing', function (): void {
    $user = athleteWithStoredRuns(1);
    $activity = Activity::query()->where('user_id', $user->id)->with(['detail', 'stream', 'user'])->firstOrFail();
    $detail = nonNull($activity->detail);

    $other = DB::connection('analytics');
    $other->statement('set session innodb_lock_wait_timeout = 1');
    $other->table('activity_details')->where('id', $detail->id)->update(['distance' => 900.0, 'record_times' => null]);
    $tries = 0;
    $waited = false;
    DB::listen(static function (QueryExecuted $query) use ($other, $detail, &$tries, &$waited): void {
        if ($query->connectionName === 'mysql' && $tries === 0 && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'for update')) {
            $tries++;
            try {
                $other->table('activity_details')->where('id', $detail->id)->update(['distance' => 700.0]);
            } catch (QueryException) {
                $waited = true;
            }
        }
    });

    try {
        app(ActivityPipeline::class)->recomputeSummary($activity, rebuildAggregates: false);

        $stored = nonNull($detail->fresh());
        expect($stored->distance)->toBe(900.0)
            ->and($stored->stream_summary)->not->toBeNull()
            ->and($stored->record_times)->toEqual(PersonalRecords::categoryValues($stored))
            ->and($tries)->toBe(1)
            ->and($waited)->toBeTrue();
    } finally {
        $other->statement('set session innodb_lock_wait_timeout = default');
        DB::table('users')->where('id', $user->id)->delete();
    }
});

it('reads streams and zones another connection stored after the recompute took the run', function (): void {
    $user = athleteWithStoredRuns(1);
    $activity = Activity::query()->where('user_id', $user->id)->with(['detail', 'user'])->firstOrFail();
    $newStreams = steadyStream(1_200, 175)['data'];
    $zones = HeartRateZones::derive(150, 45);
    $other = DB::connection('analytics');
    $replaced = false;
    DB::listen(static function (QueryExecuted $query) use ($other, $activity, $newStreams, $zones, &$replaced): void {
        if ($query->connectionName === 'mysql' && ! $replaced && str_contains($query->sql, 'for update')) {
            $replaced = true;
            $other->table('activity_streams')->where('activity_id', $activity->id)->update(['data' => json_encode($newStreams)]);
            $other->table('runner_profiles')->where('user_id', $activity->user_id)->update(['hr_zones' => json_encode($zones)]);
        }
    });

    try {
        app(ActivityPipeline::class)->recomputeSummary($activity, rebuildAggregates: false);

        $stored = ActivityDetail::query()->where('activity_id', $activity->id)->firstOrFail();
        $expected = app(ActivityPipeline::class)->summaryFor($user->refresh(), $stored, $newStreams);
        expect($replaced)->toBeTrue()
            ->and($stored->trimp_edwards)->toEqual($expected['trimp_edwards'])
            ->and($stored->stream_summary)->toEqual($expected['stream_summary']);
    } finally {
        DB::table('users')->where('id', $user->id)->delete();
    }
});

it('does not wait for a delete that already holds the streams', function (): void {
    $user = athleteWithStoredRuns(1);
    $activity = Activity::query()->where('user_id', $user->id)->with(['detail', 'user'])->firstOrFail();
    $other = DB::connection('analytics');
    $other->beginTransaction();
    $other->table('activity_streams')->where('activity_id', $activity->id)->delete();
    DB::statement('set session innodb_lock_wait_timeout = 1');

    try {
        app(ActivityPipeline::class)->recomputeSummary($activity, rebuildAggregates: false);

        expect(nonNull($activity->detail)->fresh()?->stream_summary)->not->toBeNull();
    } finally {
        $other->rollBack();
        DB::statement('set session innodb_lock_wait_timeout = default');
        DB::table('users')->where('id', $user->id)->delete();
    }
});

it('keeps zones another connection saves while a new peak is raising the max heart rate', function (): void {
    $user = athleteWithStoredRuns(1);
    nonNull($user->runnerProfile)->update(['source' => 'observed']);
    $activity = Activity::query()->where('user_id', $user->id)->with(['detail', 'user'])->firstOrFail();
    nonNull($activity->detail)->update(['max_heartrate' => 200]);
    $zones = HeartRateZones::derive(150, 45);
    $other = DB::connection('analytics');
    $other->statement('set session innodb_lock_wait_timeout = 1');
    $saved = false;
    $waited = false;
    DB::listen(static function (QueryExecuted $query) use ($other, $user, $zones, &$saved, &$waited): void {
        if ($query->connectionName !== 'mysql' || ! str_starts_with($query->sql, 'select * from `runner_profiles`')) {
            return;
        }
        $profile = $other->table('runner_profiles')->where('user_id', $user->id);
        if (! $saved) {
            $saved = true;
            $profile->update(['source' => 'manual', 'max_hr' => 205, 'hr_zones' => json_encode($zones)]);
        } elseif (str_contains($query->sql, 'for update')) {
            try {
                $profile->update(['resting_hr' => 40]);
            } catch (QueryException) {
                $waited = true;
            }
        }
    });

    try {
        app(ActivityPipeline::class)->recomputeSummary($activity, rebuildAggregates: false);

        $profile = RunnerProfile::query()->where('user_id', $user->id)->firstOrFail();
        expect($profile->source)->toBe('manual')
            ->and($profile->max_hr)->toBe(205)
            ->and($profile->hr_zones)->toEqual($zones)
            ->and($waited)->toBeTrue();
    } finally {
        $other->statement('set session innodb_lock_wait_timeout = default');
        DB::table('users')->where('id', $user->id)->delete();
    }
});

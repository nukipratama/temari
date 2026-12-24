<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Services\Run\Ingest\ActivityPipeline;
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
    $write = static fn (): int => $other->table('activity_details')->where('id', $detail->id)->update(['distance' => 900.0, 'record_times' => null]);
    $write();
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

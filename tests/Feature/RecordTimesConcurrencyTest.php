<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use App\Services\Run\Metrics\PersonalRecords;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

uses(DatabaseTruncation::class);

/** @return array<string, mixed> */
function evenRunSummary(int $secPerKm): array
{
    return ['per_km' => array_map(
        static fn (int $km): array => ['km' => $km, 'pace' => '5:30', 'elapsed_sec' => $secPerKm, 'distance_m' => 1000],
        range(1, 5),
    )];
}

it('never leaves record times from before another connection changed the run', function (array $change): void {
    $user = User::factory()->create();
    $detail = ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => 5_000,
        'stream_summary' => evenRunSummary(330),
        'start_date_local' => '2026-01-01 07:00:00',
    ]);
    DB::table('activity_details')->update(['record_times' => null]);

    $other = DB::connection('analytics');
    $other->statement('set session innodb_lock_wait_timeout = 1');
    $write = static fn (): int => $other->table('activity_details')->where('id', $detail->id)->update([...$change, 'record_times' => null]);
    $tries = 0;
    $waited = false;
    DB::listen(static function (QueryExecuted $query) use ($write, &$tries, &$waited): void {
        if ($query->connectionName === 'mysql' && $tries === 0 && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'stream_summary')) {
            $tries++;
            try {
                $write();
            } catch (QueryException) {
                $waited = true;
            }
        }
    });

    try {
        app(PersonalRecords::class)->rebuildForUser($user);
        if ($waited) {
            $write();
        }
        app(PersonalRecords::class)->rebuildForUser($user);

        $stored = $detail->fresh() ?? throw new LogicException('The run is gone.');
        expect($tries)->toBe(1)
            ->and($stored->record_times)->toEqual(PersonalRecords::categoryValues($stored))
            ->and(DB::table('personal_records')->where('user_id', $user->id)->pluck('value_sec', 'category')->sortKeys()->all())
            ->toEqual(collect(PersonalRecords::categoryValues($stored))->sortKeys()->all());
    } finally {
        $other->statement('set session innodb_lock_wait_timeout = default');
        DB::table('users')->where('id', $user->id)->delete();
    }
})->with([
    'a corrected distance' => [['distance' => 900.0]],
    'a new stream summary' => [['stream_summary' => json_encode(evenRunSummary(300))]],
]);

it('stores times from the committed values when the open transaction still reads the old ones', function (): void {
    $user = User::factory()->create();
    $detail = ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => 5_000,
        'stream_summary' => evenRunSummary(330),
        'start_date_local' => '2026-01-01 07:00:00',
    ]);
    DB::table('activity_details')->update(['record_times' => null]);

    try {
        DB::beginTransaction();
        $before = DB::table('activity_details')->where('id', $detail->id)->value('distance');
        DB::connection('analytics')->table('activity_details')->where('id', $detail->id)->update(['distance' => 900.0]);
        app(PersonalRecords::class)->storeWholeRunRecords($user);
        DB::commit();

        $stored = $detail->fresh() ?? throw new LogicException('The run is gone.');
        expect($before)->toEqual(5_000)
            ->and($stored->distance)->toBe(900.0)
            ->and($stored->record_times)->toEqual(PersonalRecords::categoryValues($stored));
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::table('users')->where('id', $user->id)->delete();
    }
});

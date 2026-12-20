<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use App\Services\Run\Metrics\PaceFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function runStoreWholeRunRecordsMigration(): void
{
    $migration = require base_path('database/migrations/2026_12_20_000001_store_whole_run_records.php');
    $migration->up();
}

function storedRun(User $user, string $date, int $secPerKm): Activity
{
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $date,
        'distance' => 5_000,
        'stream_summary' => ['per_km' => array_map(static fn (int $km): array => [
            'km' => $km, 'pace' => PaceFormatter::format((float) $secPerKm), 'elapsed_sec' => $secPerKm, 'distance_m' => 1000,
        ], range(1, 5))],
    ]);

    return $activity;
}

it('stores every athlete\'s whole-run record times, and changes nothing when run again', function (): void {
    $runner = User::factory()->create();
    $other = User::factory()->create();
    $record = storedRun($runner, '2026-09-01 06:00:00', 300);
    storedRun($runner, '2026-09-10 06:00:00', 320);
    $otherRecord = storedRun($other, '2026-09-20 06:00:00', 400);

    runStoreWholeRunRecordsMigration();
    runStoreWholeRunRecordsMigration();

    expect(ActivityDetail::query()->whereNotNull('whole_run_record_sec')->orderBy('activity_id')->pluck('whole_run_record_sec', 'activity_id')->all())
        ->toBe([$record->id => 1_500.0, $otherRecord->id => 2_000.0]);
});

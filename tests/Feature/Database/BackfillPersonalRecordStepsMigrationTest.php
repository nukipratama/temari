<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordStep;
use App\Models\User;
use App\Services\Run\Metrics\PaceFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function backfillStepsRun(User $user, string $date, int $kmSec): Activity
{
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'distance' => 1000,
        'start_date_local' => $date.' 07:00:00',
        'stream_summary' => ['per_km' => [['km' => 1, 'pace' => PaceFormatter::format((float) $kmSec), 'elapsed_sec' => $kmSec, 'distance_m' => 1000]]],
    ]);

    return $activity;
}

it('writes the steps of every record each athlete already holds, oldest first', function (): void {
    Bus::fake();
    $user = User::factory()->create();
    $first = backfillStepsRun($user, '2026-03-01', 300);
    backfillStepsRun($user, '2026-04-01', 310);
    $best = backfillStepsRun($user, '2026-05-01', 290);
    $runless = User::factory()->create();

    (require base_path('database/migrations/2026_12_20_100100_backfill_personal_record_steps.php'))->up();

    expect(PersonalRecordStep::query()->where('user_id', $user->id)->orderBy('set_at')->pluck('activity_id')->all())
        ->toBe([$first->id, $best->id])
        ->and(PersonalRecord::query()->where('user_id', $user->id)->where('category', '1km')->value('activity_id'))->toBe($best->id)
        ->and(PersonalRecordStep::query()->where('user_id', $runless->id)->exists())->toBeFalse();
});

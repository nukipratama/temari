<?php

declare(strict_types=1);

use App\Jobs\Run\PrepareForecastJob;
use App\Jobs\Run\RecalibrateTrainingHistoryJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\ActivityStream;
use App\Models\User;
use App\Services\Run\Plan\PlanRecalibrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

it('uses the user id as its unique queue key', function (): void {
    expect(new RecalibrateTrainingHistoryJob(42)->uniqueId())->toBe('42');
});

it('shares a per-user service lock that outlives its queue timeout', function (): void {
    $timeout = new ReflectionClass(RecalibrateTrainingHistoryJob::class)->getAttributes(Timeout::class)[0]->newInstance()->timeout;

    expect(RecalibrateTrainingHistoryJob::overlapLockKey(42))->toBe('training-recalibration:42')
        ->and(RecalibrateTrainingHistoryJob::overlapLockTtlSeconds())->toBeGreaterThanOrEqual($timeout);
});

it('ignores a demo user', function (): void {
    $demo = User::factory()->demo()->create();

    new RecalibrateTrainingHistoryJob($demo->id)->handle(app(PlanRecalibrationService::class));

    expect($demo->refresh()->plan_recalibration_started_at)->toBeNull();
});

it('dispatches one follow-up after a run that was marked dirty', function (): void {
    Bus::fake();
    $user = User::factory()->create();
    RecalibrateTrainingHistoryJob::markDirty($user->id);
    RecalibrateTrainingHistoryJob::markDirty($user->id);

    new RecalibrateTrainingHistoryJob($user->id)->handle(app(PlanRecalibrationService::class));

    Bus::assertDispatchedTimes(RecalibrateTrainingHistoryJob::class, 1);
    Bus::assertDispatched(fn (RecalibrateTrainingHistoryJob $job): bool => $job->userId === $user->id && $job->delay === 5);
    expect(Cache::has(RecalibrateTrainingHistoryJob::dirtyMarkerKey($user->id)))->toBeFalse();
});

it('has only the forecast prepared after a clean run', function (): void {
    Bus::fake();
    $user = User::factory()->create();

    new RecalibrateTrainingHistoryJob($user->id)->handle(app(PlanRecalibrationService::class));

    Bus::assertDispatchedTimes(PrepareForecastJob::class, 1);
    Bus::assertDispatched(fn (PrepareForecastJob $job): bool => $job->userId === $user->id);
    Bus::assertNotDispatched(RecalibrateTrainingHistoryJob::class);
});

it('queues its next step at once while runs are left, and leaves the dirty mark for the last one', function (): void {
    Bus::fake();
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create();
    ActivityStream::factory()->for($activity)->create();
    RecalibrateTrainingHistoryJob::markDirty($user->id);

    new RecalibrateTrainingHistoryJob($user->id)->handle(app(PlanRecalibrationService::class));

    Bus::assertDispatchedTimes(RecalibrateTrainingHistoryJob::class, 1);
    Bus::assertDispatched(fn (RecalibrateTrainingHistoryJob $job): bool => $job->userId === $user->id && $job->delay === null);
    Bus::assertNotDispatched(PrepareForecastJob::class);
    expect(Cache::has(RecalibrateTrainingHistoryJob::dirtyMarkerKey($user->id)))->toBeTrue()
        ->and($user->refresh()->plan_recalibration_completed_at)->toBeNull();
});

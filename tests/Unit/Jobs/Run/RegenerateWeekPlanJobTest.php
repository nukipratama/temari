<?php

declare(strict_types=1);

use App\Console\SchedulerChain;
use App\Jobs\Run\RegenerateWeekPlanJob;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Ops\MaintainerAlerter;
use App\Services\Run\Plan\PlanRegenerateCooldown;
use Illuminate\Contracts\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 00:26:00'));
afterEach(fn () => Carbon::setTestNow());

it('keys uniqueness by athlete', function (): void {
    expect(new RegenerateWeekPlanJob(42)->uniqueId())->toBe('42');
});

it('writes the plan and starts the manual regenerate cooldown only for a recently active athlete', function (): void {
    Queue::fake();
    $active = User::factory()->seenToday()->create();
    $dormant = User::factory()->create(['last_seen_at' => Carbon::today()->subDays(30)]);

    foreach ([$active, $dormant] as $user) {
        app()->call([new RegenerateWeekPlanJob($user->id), 'handle']);
    }

    $cooldown = new PlanRegenerateCooldown();
    expect(PlannedSession::query()->distinct()->count('user_id'))->toBe(2)
        ->and($cooldown->remaining($active))->not->toBeNull()
        ->and($cooldown->remaining($dormant))->toBeNull();
});

it('releases for retry when the regeneration lock is busy', function (): void {
    $user = User::factory()->create();
    $lock = Mockery::mock(CacheLock::class);
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException());
    Cache::shouldReceive('lock')->once()->andReturn($lock);
    $job = new RegenerateWeekPlanJob($user->id)->withFakeQueueInteractions();

    app()->call($job->handle(...));

    $job->assertReleased(10);
});

it('reopens the Monday gate, logs and alerts when it gives up, and closes the incident once the athlete succeeds', function (): void {
    Queue::fake();
    $log = Log::spy();
    $user = User::factory()->create();
    $incident = "plan:regenerate --user={$user->id}";
    $alerter = Mockery::mock(MaintainerAlerter::class);
    $alerter->shouldReceive('athletesFailed')->once()->with($incident, 1);
    $alerter->shouldReceive('athletesRecovered')->once()->with($incident);
    app()->instance(MaintainerAlerter::class, $alerter);
    SchedulerChain::markDoneThisWeek(SchedulerChain::PLAN_REGENERATE);

    new RegenerateWeekPlanJob($user->id)->failed(new LogicException('no plan'));

    expect(SchedulerChain::isDoneThisWeek(SchedulerChain::PLAN_REGENERATE))->toBeFalse();
    $log->shouldHaveReceived('error')->once()->with('plan.regenerate.user_failed', ['user_id' => $user->id, 'exception' => LogicException::class, 'message' => 'no plan']);

    app()->call([new RegenerateWeekPlanJob($user->id), 'handle']);
});

it('leaves the week done when a manual run gives up after Monday', function (): void {
    Carbon::setTestNow('2026-09-23 10:00:00');
    SchedulerChain::markDoneThisWeek(SchedulerChain::PLAN_REGENERATE);

    new RegenerateWeekPlanJob(42)->failed(new LogicException('no plan'));

    expect(SchedulerChain::isDoneThisWeek(SchedulerChain::PLAN_REGENERATE))->toBeTrue();
});

it('outlasts a queue backlog but gives up before the next hourly tick', function (): void {
    expect(new RegenerateWeekPlanJob(42)->retryUntil())
        ->toBeGreaterThan(Carbon::parse('2026-09-21 00:56:00'))
        ->toBeLessThan(Carbon::parse('2026-09-21 01:26:00'));
});

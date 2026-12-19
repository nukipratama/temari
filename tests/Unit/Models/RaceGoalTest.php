<?php

declare(strict_types=1);

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Enums\RaceOutcome;
use App\Events\RaceGoalChanged;
use App\Models\RaceGoal;
use App\Models\User;
use App\Support\SharedPropCacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

it('belongs to a user', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create();

    expect($race->user)->toBeInstanceOf(User::class)
        ->and($race->user->is($user))->toBeTrue();
});

it('casts race_date, distance_m, goal_time_sec and completed_at', function (): void {
    $race = RaceGoal::factory()->make([
        'user_id' => 1,
        'race_date' => '2026-12-06',
        'distance_m' => '21097',
        'goal_time_sec' => '7200',
        'completed_at' => '2026-01-01 00:00:00',
    ]);

    expect($race->race_date)->toBeInstanceOf(Carbon::class)
        ->and($race->distance_m)->toBeInt()->toBe(21097)
        ->and($race->goal_time_sec)->toBeInt()->toBe(7200)
        ->and($race->completed_at)->toBeInstanceOf(Carbon::class);
});

it('serializes race_date as the naive date, not a UTC-shifted instant', function (): void {
    $race = new RaceGoal(['race_date' => '2026-12-06']);

    expect(data_get($race->toArray(), 'race_date'))->toBe('2026-12-06');
});

it('active scope excludes races with a completed_at', function (): void {
    $user = User::factory()->create();
    $active = RaceGoal::factory()->for($user)->create();
    RaceGoal::factory()->for($user)->completed()->create();

    expect(RaceGoal::query()->where('user_id', $user->id)->active()->pluck('id')->all())
        ->toBe([$active->id]);
});

it('forgets the shared active-race cache prop on create, update and delete', function (): void {
    $user = User::factory()->create();
    $cacheKey = SharedPropCacheKey::ActiveRace->key($user->id);

    Cache::put($cacheKey, 'stale-on-create');
    $race = RaceGoal::factory()->for($user)->create();
    expect(Cache::has($cacheKey))->toBeFalse();

    Cache::put($cacheKey, 'stale-on-update');
    $race->update(['name' => 'Renamed']);
    expect(Cache::has($cacheKey))->toBeFalse();

    Cache::put($cacheKey, 'stale-on-delete');
    $race->delete();
    expect(Cache::has($cacheKey))->toBeFalse();
});

// The per-request memo is the second reader of the same fact. Setting a race
// mid-request (onboarding, then the periodizer it calls) has to be seen by it,
// or the plan is rebuilt against the race that was just replaced.
it('forgets the per-request active-race memo on create, update and delete', function (): void {
    $user = User::factory()->create();
    $resolve = app(ResolveActiveRaceAction::class);

    expect($resolve($user->id))->toBeNull();

    $race = RaceGoal::factory()->for($user)->create(['completed_at' => null]);
    expect($resolve($user->id)?->id)->toBe($race->id);

    $race->update(['completed_at' => now()]);
    expect($resolve($user->id))->toBeNull();

    $revived = RaceGoal::factory()->for($user)->create(['completed_at' => null]);
    expect($resolve($user->id)?->id)->toBe($revived->id);

    $revived->delete();
    expect($resolve($user->id))->toBeNull();
});

it('takes pacing through race day until its result is recorded or it is retired', function (array $attributes, bool $takes): void {
    Carbon::setTestNow('2026-12-20 18:00:00');

    expect(RaceGoal::factory()->make(['race_date' => '2026-12-20', 'completed_at' => null, 'outcome' => null, ...$attributes])->takesPacing())->toBe($takes);

    Carbon::setTestNow();
})->with([
    'race day' => [[], true],
    'pending' => [['outcome' => RaceOutcome::Pending], true],
    'ahead' => [['race_date' => '2026-12-27'], true],
    'the day after' => [['race_date' => '2026-12-19'], false],
    'result recorded' => [['outcome' => RaceOutcome::Confirmed], false],
    'retired' => [['completed_at' => '2026-12-20 10:00:00'], false],
]);

it('casts its outcome, finish time and recorded-at, and reads null for a legacy row', function (): void {
    $legacy = RaceGoal::factory()->create();
    $recorded = RaceGoal::factory()->make([
        'outcome' => 'confirmed',
        'finish_time_sec' => '2950',
        'outcome_recorded_at' => '2026-10-02 08:00:00',
    ]);

    expect($legacy->refresh()->outcome)->toBeNull()
        ->and($recorded->outcome)->toBe(RaceOutcome::Confirmed)
        ->and($recorded->finish_time_sec)->toBeInt()->toBe(2950)
        ->and($recorded->outcome_recorded_at)->toBeInstanceOf(Carbon::class);
});

it('announces a race set, revised, moved, retired or deleted, and stays quiet on a rename or a reminder stamp', function (Closure $change, int $announced): void {
    $race = RaceGoal::factory()->create(['name' => 'City half']);
    $events = Event::fake([RaceGoalChanged::class]);

    $change($race);

    $events->assertDispatchedTimes(RaceGoalChanged::class, $announced);
    if ($announced > 0) {
        $events->assertDispatched(RaceGoalChanged::class, fn (RaceGoalChanged $event): bool => $event->userId === $race->user_id);
    }
})->with([
    'set' => [fn (RaceGoal $race) => RaceGoal::factory()->for($race->user)->create(), 1],
    'goal time' => [fn (RaceGoal $race) => $race->update(['goal_time_sec' => $race->goal_time_sec - 60]), 1],
    'race date' => [fn (RaceGoal $race) => $race->update(['race_date' => $race->race_date->copy()->addWeek()]), 1],
    'retired' => [fn (RaceGoal $race) => $race->update(['completed_at' => now()]), 1],
    'deleted' => [fn (RaceGoal $race) => $race->delete(), 1],
    'renamed' => [fn (RaceGoal $race) => $race->update(['name' => 'Harbour half']), 0],
    'reminder stamp' => [fn (RaceGoal $race) => $race->forceFill(['reminded_for_date' => Carbon::today()])->save(), 0],
]);

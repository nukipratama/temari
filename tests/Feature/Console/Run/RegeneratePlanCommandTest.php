<?php

declare(strict_types=1);

use App\Actions\Run\Plan\ResolveTrainingPreferenceAction;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\TrainingPreference;
use Illuminate\Support\Facades\Queue;
use App\Models\User;
use Illuminate\Support\Carbon;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\WeeklySnapshot;
use App\Enums\PlanPhase;
use App\Notifications\PlanWeekNotification;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\PlanRegenerateCooldown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('regenerates the plan for every user', function (): void {
    $a = User::factory()->create();
    $b = User::factory()->create();

    $this->artisan('plan:regenerate')
        ->expectsOutputToContain('Regenerated the plan for 2 user(s).')
        ->assertSuccessful();

    expect(PlannedSession::query()->where('user_id', $a->id)->exists())->toBeTrue()
        ->and(PlannedSession::query()->where('user_id', $b->id)->exists())->toBeTrue();
});

it('limits to a single user via --user', function (): void {
    $a = User::factory()->create();
    $b = User::factory()->create();

    $this->artisan("plan:regenerate --user={$a->id}")
        ->expectsOutputToContain('Regenerated the plan for 1 user(s).')
        ->assertSuccessful();

    expect(PlannedSession::query()->where('user_id', $a->id)->exists())->toBeTrue()
        ->and(PlannedSession::query()->where('user_id', $b->id)->exists())->toBeFalse();
});

/**
 * A race whose day had passed made PhaseSchedule::forRace() count a negative
 * number of weeks and array_fill() throw, taking every athlete after the thrower
 * in the same run with it.
 */
it('regenerates a user whose race day has passed instead of throwing', function (): void {
    Carbon::setTestNow('2026-09-08 10:00:00');
    $user = User::factory()->create();
    RaceGoal::query()->create([
        'user_id' => $user->id,
        'race_date' => Carbon::today()->subDays(21)->toDateString(),
        'distance_m' => 21_097,
        'goal_time_sec' => 7_200,
        'name' => 'already run',
    ]);

    $this->artisan('plan:regenerate', ['--user' => $user->id])->assertSuccessful();

    Carbon::setTestNow();
});

it('keeps regenerating later athletes when one athlete throws, and fails the run', function (): void {
    $failing = User::factory()->create();
    $later = User::factory()->create();
    $realPreference = app(ResolveTrainingPreferenceAction::class);
    $preference = Mockery::mock(ResolveTrainingPreferenceAction::class);
    $preference->shouldReceive('__invoke')->andReturnUsing(
        static fn (int $userId): ?TrainingPreference => $userId === $failing->id
            ? throw new LogicException('test regenerate failure')
            : $realPreference($userId),
    );
    app()->instance(ResolveTrainingPreferenceAction::class, $preference);

    $this->artisan('plan:regenerate')
        ->expectsOutputToContain('Regenerated the plan for 1 user(s). 1 failed; see the log.')
        ->assertFailed();

    expect(PlannedSession::query()->where('user_id', $failing->id)->exists())->toBeFalse()
        ->and(PlannedSession::query()->where('user_id', $later->id)->exists())->toBeTrue();
});

it('regenerates the plan for a dormant athlete too', function (): void {
    Queue::fake();
    $active = User::factory()->seenToday()->create();
    $dormant = User::factory()->create(['last_seen_at' => Carbon::today()->subDays(30)]);

    $this->artisan('plan:regenerate')
        ->expectsOutputToContain('Regenerated the plan for 2 user(s).')
        ->assertSuccessful();

    expect(PlannedSession::query()->where('user_id', $dormant->id)->exists())->toBeTrue();
});

it('starts the manual regenerate cooldown only for recently active athletes', function (): void {
    Queue::fake();
    $active = User::factory()->seenToday()->create();
    $dormant = User::factory()->create(['last_seen_at' => Carbon::today()->subDays(30)]);

    $this->artisan('plan:regenerate')->assertSuccessful();

    $cooldown = new PlanRegenerateCooldown();
    expect($cooldown->remaining($active))->not->toBeNull()
        ->and($cooldown->remaining($dormant))->toBeNull();
});

function athleteFallenUnderTheirLevel(bool $demo = false): User
{
    $user = $demo ? User::factory()->demo()->create() : User::factory()->create();
    foreach (range(1, 12) as $i) {
        $sunday = Carbon::parse('2026-09-21')->subWeeks($i)->addDays(6);
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $sunday->toDateString(), 'distance_km' => 20.0, 'runs' => 4]);
        ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
            'distance' => 10_000,
            'moving_time' => 3_600,
            'elapsed_time' => 3_600,
            'start_date_local' => $sunday->copy()->setTime(7, 0),
        ]);
    }
    Season::factory()->for($user)->create(['starts_at' => '2026-08-03', 'ends_at' => '2026-10-25', 'anchor_weekly_volume_km' => 30.0]);

    return $user;
}

it('tells an athlete once when the Monday rebuild moves their level, however often it runs again', function (): void {
    Notification::fake();
    Carbon::setTestNow('2026-09-21 00:26:00');
    $user = athleteFallenUnderTheirLevel();
    $demo = athleteFallenUnderTheirLevel(demo: true);

    $this->artisan('plan:regenerate')->assertSuccessful();
    $this->artisan('plan:regenerate')->assertSuccessful();

    expect(Season::query()->where('user_id', $user->id)->sole()->anchor_weekly_volume_km)->toBe(20.0);
    Notification::assertSentToTimes($user, PlanWeekNotification::class, 1);
    Notification::assertNotSentTo($demo, PlanWeekNotification::class);
    expect(new PlanWeekNotification('2026-09-21')->toInbox($user)->title)->toBe('Your plan moved down this week, from 30 to 20 km');
    Carbon::setTestNow();
});

it('tells a trial still ahead from the Monday rebuild only, never from a manual run later in the week', function (string $now, int $sent): void {
    Notification::fake();
    Carbon::setTestNow($now);
    $user = User::factory()->create();
    $trial = new TimeTrial(5_000, 1_450);
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-27', 'phase' => PlanPhase::Build, 'session_type' => $trial->sessionType(), 'pinned' => true, ...$trial->prescription()->toArray()]);

    $this->artisan('plan:regenerate')->assertSuccessful();

    Notification::assertSentToTimes($user, PlanWeekNotification::class, $sent);
    Carbon::setTestNow();
})->with([
    'the scheduled Monday run' => ['2026-09-21 00:26:00', 1],
    'a manual Saturday run' => ['2026-09-26 10:00:00', 0],
]);

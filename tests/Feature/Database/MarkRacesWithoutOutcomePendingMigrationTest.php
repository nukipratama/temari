<?php

declare(strict_types=1);

use App\Enums\RaceOutcome;
use App\Models\RaceGoal;
use App\Models\User;
use App\Notifications\RaceOutcomeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-28 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

function runMarkRacesWithoutOutcomePendingMigration(): void
{
    $migration = require base_path('database/migrations/2026_12_22_000000_mark_races_without_outcome_pending.php');
    $migration->up();
}

it('asks how a race went when it was created before outcomes existed and run after', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->completed()->create(['race_date' => '2026-12-27', 'outcome' => null]);
    $this->artisan('race:ask-outcome')->expectsOutputToContain('Asked 0 users')->assertSuccessful();

    runMarkRacesWithoutOutcomePendingMigration();

    $this->artisan('race:ask-outcome')->expectsOutputToContain('Asked 1 users')->assertSuccessful();
    Notification::assertSentTo($user, RaceOutcomeNotification::class, fn (RaceOutcomeNotification $n): bool => $n->race->is($race));
});

it('marks only races without an outcome dated from the day outcomes were added', function (string $raceDate, ?RaceOutcome $before, ?RaceOutcome $after): void {
    $race = RaceGoal::factory()->create(['race_date' => $raceDate, 'outcome' => $before]);

    runMarkRacesWithoutOutcomePendingMigration();

    expect($race->refresh()->outcome)->toBe($after);
})->with([
    'the day outcomes were added' => ['2026-10-02', null, RaceOutcome::Pending],
    'still ahead' => ['2027-03-06', null, RaceOutcome::Pending],
    'the day before' => ['2026-10-01', null, null],
    'confirmed' => ['2026-11-29', RaceOutcome::Confirmed, RaceOutcome::Confirmed],
    'cancelled' => ['2027-03-06', RaceOutcome::Cancelled, RaceOutcome::Cancelled],
]);

it('tells a race retired before its day from one closed on or after it', function (string $completedAt, ?RaceOutcome $after): void {
    $race = RaceGoal::factory()->create(['race_date' => '2026-11-29', 'completed_at' => $completedAt, 'outcome' => null]);

    runMarkRacesWithoutOutcomePendingMigration();

    expect($race->refresh()->outcome)->toBe($after);
})->with([
    'replaced or called off earlier' => ['2026-09-20 10:00:00', null],
    'the evening before' => ['2026-11-28 23:59:59', null],
    'on race day' => ['2026-11-29 00:00:00', RaceOutcome::Pending],
    'closed the morning after' => ['2026-11-30 00:10:00', RaceOutcome::Pending],
]);

<?php

declare(strict_types=1);

use App\Enums\PlannedSessionStatus;
use App\Enums\RaceChangeKind;
use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\RaceGoalChange;
use App\Models\User;
use App\Services\Run\Plan\RecommendationHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-22 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

function runSettleRaceDaysMigration(): void
{
    (require base_path('database/migrations/2026_12_22_100100_settle_race_days_left_by_postponements.php'))->up();
}

function gradedRaceDay(User $user, string $date): PlannedSession
{
    return PlannedSession::factory()->for($user)->create([
        'date' => $date,
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
        'status' => PlannedSessionStatus::Partial,
        'compliance_score' => 50,
        'prescribed_km' => 10.0,
    ]);
}

function leftBehindRun(User $user, string $date, int $distanceM): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => $date.' 07:00:00', 'distance' => $distanceM]);
}

function raceChange(RaceGoal $race, RaceChangeKind $kind, string $raceDate, string $at): void
{
    RaceGoalChange::query()->forceCreate(['race_goal_id' => $race->id, 'user_id' => $race->user_id, 'kind' => $kind, 'race_date' => $raceDate, 'created_at' => $at]);
}

it('settles every day a race was postponed away from, with or without a run', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-27']);
    raceChange($race, RaceChangeKind::Created, '2026-11-29', '2026-10-10 08:00:00');
    raceChange($race, RaceChangeKind::Postponed, '2026-12-13', '2026-11-29 18:00:00');
    raceChange($race, RaceChangeKind::Revised, '2026-12-13', '2026-12-01 18:00:00');
    raceChange($race, RaceChangeKind::Postponed, '2026-12-27', '2026-12-14 00:02:00');
    $ran = gradedRaceDay($user, '2026-11-29');
    leftBehindRun($user, '2026-11-29', 5_000);
    $unrun = gradedRaceDay($user, '2026-12-13');
    $ahead = PlannedSession::factory()->for($user)->create(['date' => '2026-12-27', 'session_type' => SessionType::Race, 'race_distance_m' => 10_000]);

    runSettleRaceDaysMigration();
    runSettleRaceDaysMigration();

    expect($ran->refresh()->only(['session_type', 'status', 'compliance_score', 'prescribed_km']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100, 'prescribed_km' => 5.0])
        ->and($unrun->refresh()->only(['session_type', 'status', 'compliance_score']))->toBe(['session_type' => SessionType::Rest, 'status' => PlannedSessionStatus::Done, 'compliance_score' => null])
        ->and($ahead->refresh()->only(['session_type', 'status']))->toBe(['session_type' => SessionType::Race, 'status' => PlannedSessionStatus::Planned]);
});

it('finds the day left by a race older than its own history, and only that day', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-08-30', 'completed_at' => '2026-08-31 00:04:00']);
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-27', 'created_at' => '2026-09-20 10:00:00']);
    raceChange($race, RaceChangeKind::Postponed, '2026-12-27', '2026-11-29 18:00:00');
    $raced = gradedRaceDay($user, '2026-08-30');
    $left = gradedRaceDay($user, '2026-11-29');
    $other = gradedRaceDay(User::factory()->create(), '2026-11-29');

    runSettleRaceDaysMigration();

    expect($left->refresh()->session_type)->toBe(SessionType::Rest)
        ->and($raced->refresh()->session_type)->toBe(SessionType::Race)
        ->and($other->refresh()->session_type)->toBe(SessionType::Race);
});

it('leaves the race day of a race that was cancelled, replaced or run', function (RaceChangeKind $kind, RaceOutcome $outcome): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'completed_at' => '2026-12-14 08:00:00', 'outcome' => $outcome]);
    raceChange($race, RaceChangeKind::Created, '2026-11-29', '2026-10-10 08:00:00');
    raceChange($race, RaceChangeKind::Postponed, '2026-12-13', '2026-11-20 08:00:00');
    raceChange($race, $kind, '2026-12-13', '2026-12-14 08:00:00');
    $row = gradedRaceDay($user, '2026-12-13');

    runSettleRaceDaysMigration();

    expect($row->refresh()->only(['session_type', 'status', 'race_distance_m']))->toBe(['session_type' => SessionType::Race, 'status' => PlannedSessionStatus::Partial, 'race_distance_m' => 10_000]);
})->with([
    'cancelled' => [RaceChangeKind::Cancelled, RaceOutcome::Cancelled],
    'replaced' => [RaceChangeKind::Replaced, RaceOutcome::Pending],
    'run' => [RaceChangeKind::Outcome, RaceOutcome::Confirmed],
]);

it('settles race day when the race was postponed that day and the plan was rebuilt over it', function (bool $hasHistory): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-27', 'created_at' => '2026-09-20 10:00:00']);
    if ($hasHistory) {
        raceChange($race, RaceChangeKind::Created, '2026-12-06', '2026-10-10 08:00:00');
    } else {
        app(RecommendationHistory::class)->record($user->id, '2026-12-06', ['session_type' => 'race'], ['session_type' => 'race', 'distance_km' => 10.0, 'skipped' => false]);
    }
    raceChange($race, RaceChangeKind::Postponed, '2026-12-27', '2026-12-06 18:00:00');
    $rebuilt = PlannedSession::factory()->for($user)->create(['date' => '2026-12-06', 'session_type' => SessionType::Long, 'status' => PlannedSessionStatus::Partial, 'compliance_score' => 50]);
    leftBehindRun($user, '2026-12-06', 5_000);

    runSettleRaceDaysMigration();

    expect($rebuilt->refresh()->only(['session_type', 'status', 'race_moved_ran_km']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'race_moved_ran_km' => 5.0]);
})->with(['race with history' => true, 'race older than its history' => false]);

it('leaves a session the athlete placed, or one no race was shown for, on the day a race was postponed', function (bool $pinned): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-27', 'created_at' => '2026-09-20 10:00:00']);
    if ($pinned) {
        raceChange($race, RaceChangeKind::Created, '2026-12-06', '2026-10-10 08:00:00');
    }
    raceChange($race, RaceChangeKind::Postponed, '2026-12-27', '2026-12-06 18:00:00');
    $row = PlannedSession::factory()->for($user)->create(['date' => '2026-12-06', 'session_type' => SessionType::Tempo, 'pinned' => $pinned]);

    runSettleRaceDaysMigration();

    expect($row->refresh()->only(['session_type', 'race_moved_ran_km']))->toBe(['session_type' => SessionType::Tempo, 'race_moved_ran_km' => null]);
})->with(['placed by the athlete' => true, 'no race shown' => false]);

it('leaves a race day from before a race without history was created', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-09-13', 'completed_at' => '2026-09-01 10:00:00']);
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-27', 'created_at' => '2026-09-20 10:00:00']);
    raceChange($race, RaceChangeKind::Postponed, '2026-12-27', '2026-11-29 18:00:00');
    $calledOff = gradedRaceDay($user, '2026-09-13');
    $movedByHand = gradedRaceDay($user, '2026-08-29');

    runSettleRaceDaysMigration();

    expect($calledOff->refresh()->session_type)->toBe(SessionType::Race)
        ->and($movedByHand->refresh()->session_type)->toBe(SessionType::Race);
});

it('finds the day left by a race older than its own history when an earlier version of it was retired before that day', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-11-29', 'completed_at' => '2026-09-20 10:00:00']);
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-27', 'created_at' => '2026-09-20 10:00:00']);
    raceChange($race, RaceChangeKind::Postponed, '2026-12-27', '2026-11-29 18:00:00');
    $left = gradedRaceDay($user, '2026-11-29');

    runSettleRaceDaysMigration();

    expect($left->refresh()->session_type)->toBe(SessionType::Rest);
});

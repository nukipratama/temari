<?php

declare(strict_types=1);

use App\Enums\RaceChangeKind;
use App\Enums\RaceIntent;
use App\Enums\RaceOutcome;
use App\Jobs\Run\CheckFitnessImprovementJob;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Plan\RaceGoalService;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-05 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function raceGoalService(): RaceGoalService
{
    return app(RaceGoalService::class);
}

function seasonService(): SeasonService
{
    return app(SeasonService::class);
}

/**
 * @param  array{race_date?: string, distance_m?: int, goal_time_sec?: int, name?: string|null}  $overrides
 * @return array{race_date: string, distance_m: int, goal_time_sec: int, name: string|null}
 */
function submission(array $overrides = []): array
{
    return [
        'race_date' => Carbon::today()->addWeeks(10)->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
        'name' => 'Jakarta 10K',
        ...$overrides,
    ];
}

it('creates the first event as pending with a creation entry in its history', function (): void {
    $user = User::factory()->create();
    $race = raceGoalService()->submit($user, submission(), RaceIntent::Update);
    $change = nonNull($race->changes->first());

    expect($race->outcome)->toBe(RaceOutcome::Pending)
        ->and($race->completed_at)->toBeNull()
        ->and($race->changes)->toHaveCount(1)
        ->and($change->kind)->toBe(RaceChangeKind::Created)
        ->and($change->goal_time_sec)->toBe(3_000);
});

it('keeps the event and its season when only the target time is revised', function (): void {
    $user = User::factory()->create();
    $race = raceGoalService()->submit($user, submission(), RaceIntent::Update);
    $season = seasonService()->ensureCurrent($user, Carbon::today());

    $revised = raceGoalService()->submit($user, submission(['goal_time_sec' => 2_900]), RaceIntent::Update);

    expect($revised->id)->toBe($race->id)
        ->and($revised->goal_time_sec)->toBe(2_900)
        ->and($revised->changes->pluck('kind')->all())->toBe([RaceChangeKind::Created, RaceChangeKind::Revised])
        ->and($revised->changes->pluck('goal_time_sec')->all())->toBe([3_000, 2_900])
        ->and(seasonService()->ensureCurrent($user, Carbon::today())->id)->toBe($season->id);
});

it('treats a date change as a postponement that keeps the season and the old date on record', function (): void {
    $user = User::factory()->create();
    $race = raceGoalService()->submit($user, submission(), RaceIntent::Update);
    $season = seasonService()->ensureCurrent($user, Carbon::today());
    $oldDate = $race->race_date->toDateString();
    $newDate = Carbon::today()->addWeeks(14)->toDateString();

    $moved = raceGoalService()->submit($user, submission(['race_date' => $newDate]), RaceIntent::Update);
    $sameSeason = seasonService()->ensureCurrent($user, Carbon::today());

    expect($moved->id)->toBe($race->id)
        ->and($moved->changes->pluck('kind')->all())->toBe([RaceChangeKind::Created, RaceChangeKind::Postponed])
        ->and($moved->changes->map(fn ($change) => nonNull($change->race_date)->toDateString())->all())->toBe([$oldDate, $newDate])
        ->and($sameSeason->id)->toBe($season->id)
        ->and(nonNull($sameSeason->ends_at)->toDateString())->toBe($newDate);
});

it('changes nothing when the same revision is submitted twice', function (): void {
    $user = User::factory()->create();
    raceGoalService()->submit($user, submission(), RaceIntent::Update);
    $revised = raceGoalService()->submit($user, submission(['goal_time_sec' => 2_900]), RaceIntent::Update);
    $again = raceGoalService()->submit($user, submission(['goal_time_sec' => 2_900]), RaceIntent::Update);

    expect($again->id)->toBe($revised->id)
        ->and($again->wasChanged())->toBeFalse()
        ->and($again->changes()->count())->toBe(2);
});

it('does not record a history entry for a rename alone', function (): void {
    $user = User::factory()->create();
    raceGoalService()->submit($user, submission(), RaceIntent::Update);
    $renamed = raceGoalService()->submit($user, submission(['name' => 'Renamed']), RaceIntent::Update);

    expect($renamed->name)->toBe('Renamed')
        ->and($renamed->changes()->count())->toBe(1);
});

it('refuses to revise an event into a different distance', function (): void {
    $user = User::factory()->create();
    raceGoalService()->submit($user, submission(), RaceIntent::Update);

    expect(fn () => raceGoalService()->submit($user, submission(['distance_m' => 21_097]), RaceIntent::Update))
        ->toThrow(ValidationException::class);
    expect(RaceGoal::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('starts a new event and a new season on an explicit new-event intent', function (): void {
    $user = User::factory()->create();
    $first = raceGoalService()->submit($user, submission(), RaceIntent::Update);
    $firstSeason = seasonService()->ensureCurrent($user, Carbon::today());

    Carbon::setTestNow('2026-10-06 08:00:00');
    $second = raceGoalService()->submit($user, submission(['distance_m' => 21_097, 'goal_time_sec' => 6_600, 'name' => 'Half']), RaceIntent::New);
    $secondSeason = seasonService()->ensureCurrent($user, Carbon::today());

    expect($second->id)->not->toBe($first->id)
        ->and($first->refresh()->completed_at)->not->toBeNull()
        ->and($first->refresh()->outcome)->toBe(RaceOutcome::Cancelled)
        ->and($first->refresh()->changes->pluck('kind')->last())->toBe(RaceChangeKind::Replaced)
        ->and($second->outcome)->toBe(RaceOutcome::Pending)
        ->and($secondSeason->id)->not->toBe($firstSeason->id)
        ->and($secondSeason->race_goal_id)->toBe($second->id)
        ->and(RaceGoal::query()->where('user_id', $user->id)->active()->count())->toBe(1);
});

it('does not start a second event when the same new-event submission repeats', function (): void {
    $user = User::factory()->create();
    raceGoalService()->submit($user, submission(), RaceIntent::Update);
    $second = raceGoalService()->submit($user, submission(['name' => 'Other', 'goal_time_sec' => 2_950]), RaceIntent::New);
    $repeat = raceGoalService()->submit($user, submission(['name' => 'Other', 'goal_time_sec' => 2_950]), RaceIntent::New);

    expect($repeat->id)->toBe($second->id)
        ->and(RaceGoal::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('keeps a passed unconfirmed event pending when a new event replaces it', function (): void {
    $user = User::factory()->create();
    $passed = RaceGoal::factory()->for($user)->create([
        'race_date' => Carbon::today()->subDay()->toDateString(),
        'outcome' => RaceOutcome::Pending,
    ]);

    raceGoalService()->submit($user, submission(), RaceIntent::New);

    expect($passed->refresh()->outcome)->toBe(RaceOutcome::Pending)
        ->and($passed->refresh()->completed_at)->not->toBeNull();
});

it('cancels the active event once and records it', function (): void {
    $user = User::factory()->create();
    $race = raceGoalService()->submit($user, submission(), RaceIntent::Update);

    $cancelled = raceGoalService()->cancel($user);
    $again = raceGoalService()->cancel($user);

    expect($cancelled?->id)->toBe($race->id)
        ->and($again)->toBeNull()
        ->and($race->refresh()->outcome)->toBe(RaceOutcome::Cancelled)
        ->and($race->refresh()->completed_at)->not->toBeNull()
        ->and($race->refresh()->changes->pluck('kind')->all())->toBe([RaceChangeKind::Created, RaceChangeKind::Cancelled]);
});

it('creates for onboarding only when no event is active', function (): void {
    $user = User::factory()->create();
    $first = raceGoalService()->createUnlessActive($user, submission());
    $second = raceGoalService()->createUnlessActive($user, submission(['name' => 'Ignored']));

    expect($second->id)->toBe($first->id)
        ->and($second->name)->toBe('Jakarta 10K')
        ->and(RaceGoal::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('never touches another athlete\'s event', function (): void {
    $user = User::factory()->create();
    $other = RaceGoal::factory()->create(['outcome' => RaceOutcome::Pending]);

    raceGoalService()->submit($user, submission(), RaceIntent::New);
    raceGoalService()->cancel($user);

    expect($other->refresh()->completed_at)->toBeNull()
        ->and($other->refresh()->outcome)->toBe(RaceOutcome::Pending);
});

it('re-checks fitness after a race change or cancellation, but not at onboarding or for the demo user', function (): void {
    Queue::fake();
    $switcher = User::factory()->create();
    $canceller = User::factory()->create();
    $demo = User::factory()->create(['is_demo' => true]);

    raceGoalService()->createUnlessActive($switcher, submission());
    raceGoalService()->createUnlessActive($canceller, submission());
    expect(pushedJobs(CheckFitnessImprovementJob::class))->toHaveCount(0);

    raceGoalService()->submit($switcher, submission(['distance_m' => 42_195]), RaceIntent::New);
    raceGoalService()->cancel($canceller);
    raceGoalService()->submit($demo, submission(), RaceIntent::New);

    expect(pushedJobs(CheckFitnessImprovementJob::class)->map(fn (CheckFitnessImprovementJob $job): int => $job->userId)->all())
        ->toBe([$switcher->id, $canceller->id]);
});

it('does not re-check fitness for a revision, which keeps the distance', function (): void {
    $user = User::factory()->create();
    raceGoalService()->createUnlessActive($user, submission());
    $queue = Queue::fake();

    raceGoalService()->submit($user, submission(['goal_time_sec' => 2_900]), RaceIntent::Update);
    raceGoalService()->cancel(User::factory()->create());

    expect($queue->pushed(CheckFitnessImprovementJob::class))->toHaveCount(0);
});

/** @param  array<string, mixed>  $overrides */
function closedRace(User $user, array $overrides = []): RaceGoal
{
    return RaceGoal::factory()->for($user)->completed()->create([
        'race_date' => Carbon::today()->subDay()->toDateString(),
        'outcome' => RaceOutcome::Pending,
        ...$overrides,
    ]);
}

it('reopens a race closed after its day when a new date is entered within a week', function (int $daysAgo): void {
    $user = User::factory()->create();
    $race = closedRace($user, ['race_date' => Carbon::today()->subDays($daysAgo)->toDateString()]);
    $queue = Queue::fake();

    $moved = raceGoalService()->submit($user, submission(), RaceIntent::Update);

    expect($moved->id)->toBe($race->id)
        ->and($moved->refresh()->completed_at)->toBeNull()
        ->and($moved->race_date->toDateString())->toBe(submission()['race_date'])
        ->and($moved->changes->pluck('kind')->all())->toBe([RaceChangeKind::Postponed])
        ->and($queue->pushed(CheckFitnessImprovementJob::class))->toHaveCount(0);
})->with([1, 7]);

it('starts a new race rather than reopening one that should stay closed', function (array $closed, array $submitted, RaceIntent $intent): void {
    $user = User::factory()->create();
    $race = closedRace($user, $closed);
    $date = $race->race_date->toDateString();

    $new = raceGoalService()->submit($user, submission($submitted), $intent);

    expect($new->id)->not->toBe($race->id)
        ->and($race->refresh()->completed_at)->not->toBeNull()
        ->and($race->race_date->toDateString())->toBe($date);
})->with([
    'confirmed' => [['outcome' => RaceOutcome::Confirmed], [], RaceIntent::Update],
    'not run' => [['outcome' => RaceOutcome::DidNotRun], [], RaceIntent::Update],
    'cancelled' => [['outcome' => RaceOutcome::Cancelled], [], RaceIntent::Update],
    'older than a week' => [['race_date' => '2026-09-27'], [], RaceIntent::Update],
    'a different distance' => [[], ['distance_m' => 21_097], RaceIntent::Update],
    'an explicit new race' => [[], [], RaceIntent::New],
]);

it('never reopens a replaced race once the one after it is gone', function (): void {
    $user = User::factory()->create();
    $replaced = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->subDay()->toDateString(), 'outcome' => RaceOutcome::Pending]);
    raceGoalService()->submit($user, submission(), RaceIntent::New);
    raceGoalService()->cancel($user);

    $next = raceGoalService()->submit($user, submission(), RaceIntent::Update);

    expect($next->id)->not->toBe($replaced->id)
        ->and($replaced->refresh()->completed_at)->not->toBeNull();
});

it('never reopens another athlete\'s race', function (): void {
    $other = closedRace(User::factory()->create());

    raceGoalService()->submit(User::factory()->create(), submission(), RaceIntent::Update);

    expect($other->refresh()->completed_at)->not->toBeNull();
});

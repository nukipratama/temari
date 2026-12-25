<?php

declare(strict_types=1);

use App\Enums\RaceIntent;
use App\Enums\RaceOutcome;
use App\Jobs\Run\PrepareForecastJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PerformanceEvidence;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\PacingStrategy;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlannedSplit;
use App\Services\Run\Plan\RaceGoalService;
use App\Services\Run\Plan\RacePresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-05 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function racePresenterGoalService(): RaceGoalService
{
    return app(RaceGoalService::class);
}

function racePresenter(): RacePresenter
{
    return app(RacePresenter::class);
}

it('presents the requested target beside the supported effort and the event history', function (): void {
    $user = User::factory()->create();
    PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => Activity::factory()->for($user)->create()->id, 'kind' => 'test', 'distance_m' => 10_000, 'elapsed_time_sec' => 4200,
        'performed_on' => Carbon::today()->subWeek(), 'confirmed_at' => now(),
    ]);
    $race = racePresenterGoalService()->submit($user, ['race_date' => Carbon::today()->addWeeks(4)->toDateString(), 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    $race = racePresenterGoalService()->submit($user, ['race_date' => Carbon::today()->addWeeks(5)->toDateString(), 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);

    $payload = racePresenter()->present($user, $race->refresh());

    expect($payload['goal_time_sec'])->toBe(3000)
        ->and($payload['ambition']['state'])->toBe('unsupported')
        ->and($payload['ambition']['target_time_sec'])->toBe(3000)
        ->and($payload['ambition']['supported_time_sec'])->toBeGreaterThan(4000)
        ->and($payload['support'])->toBe(['mode' => 'road', 'dedicated_preparation' => true, 'limitation' => null])
        ->and(array_column($payload['history'], 'kind'))->toBe(['created', 'postponed']);
});

it('states the honest limit for a race beyond the marathon', function (): void {
    $user = User::factory()->create();
    $race = racePresenterGoalService()->submit($user, ['race_date' => Carbon::today()->addWeeks(12)->toDateString(), 'distance_m' => 80_000, 'goal_time_sec' => 36_000, 'name' => null], RaceIntent::Update);

    $payload = racePresenter()->present($user, $race);

    expect($payload['support']['mode'])->toBe('general_maintenance')
        ->and($payload['support']['dedicated_preparation'])->toBeFalse()
        ->and($payload['support']['limitation'])->toContain('ultra')
        ->and($payload['ambition']['state'])->toBe('unknown');
});

it('presents a race\'s pacing at its position, or the default, with every position\'s splits', function (?int $stored, int $position): void {
    $race = RaceGoal::factory()->make(['race_date' => '2026-10-18', 'distance_m' => 10_000, 'goal_time_sec' => 3_000, 'pacing_position' => $stored]);

    $pacing = racePresenter()->pacing($race);

    expect($pacing['position'])->toBe($position)
        ->and($pacing['editable'])->toBeTrue()
        ->and(array_keys($pacing['by_position']))->toBe(range(-6, 6))
        ->and($pacing['by_position'][-6])->toBe(array_map(fn (PlannedSplit $split): array => $split->toArray(), PacingStrategy::splits(10_000, 3_000, -6)));
})->with([
    'set by the athlete' => [2, 2],
    'left alone' => [null, PacingStrategy::DEFAULT_POSITION],
]);

it('presents a race\'s pacing as fixed once the race is over', function (): void {
    $race = RaceGoal::factory()->make(['race_date' => '2026-10-04', 'distance_m' => 5_000, 'goal_time_sec' => 1_500]);

    expect(racePresenter()->pacing($race)['editable'])->toBeFalse();
});

it('presents a passed race with its outcome and no suggestion once confirmed', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->completed()->create([
        'race_date' => '2026-10-04', 'outcome' => RaceOutcome::Confirmed, 'finish_time_sec' => 2_950, 'outcome_recorded_at' => '2026-10-05 08:00:00',
    ]);

    $payload = racePresenter()->presentPast($race);

    expect($payload['outcome'])->toMatchArray(['state' => 'confirmed', 'finish_time_sec' => 2_950, 'suggestion' => null])
        ->and($payload['outcome']['recorded_at'])->not->toBeNull()
        ->and($payload['race_date'])->toBe('2026-10-04');
});

it('reads a pending race as pending and offers the matched run', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->completed()->create(['race_date' => '2026-10-04', 'distance_m' => 10_000, 'outcome' => RaceOutcome::Pending]);
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => '2026-10-04 07:00:00', 'distance' => 10_000.0, 'elapsed_time' => 3_000]);

    $payload = racePresenter()->presentPast($race);

    expect($payload['outcome']['state'])->toBe('pending')
        ->and(data_get($payload['outcome']['suggestion'], 'activity_id'))->toBe($activity->id);
});

it('says whether the athlete keeps their target or date and whether race week is here', function (int $days, bool $raceWeek): void {
    $race = RaceGoal::factory()->create(['race_date' => Carbon::today()->addDays($days)->toDateString(), 'target_kept_at' => now(), 'date_kept_at' => $raceWeek ? null : now()]);

    $payload = racePresenter()->present($race->user, $race);

    expect($payload['target_kept'])->toBeTrue()->and($payload['date_kept'])->toBe(! $raceWeek)->and($payload['race_week'])->toBe($raceWeek);
})->with([[8, false], [7, true], [0, true]]);

function racePresenterShortRace(int $weeks): RaceGoal
{
    $user = User::factory()->create();
    foreach (range(1, 6) as $i) {
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => Carbon::today()->subDay()->subWeeks($i - 1)->toDateString(), 'distance_km' => 10.0, 'runs' => 3]);
        ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['distance' => 4_000, 'moving_time' => 1_700, 'elapsed_time' => 1_700, 'start_date_local' => Carbon::today()->subDay()->subWeeks($i - 1)->setTime(7, 0)]);
    }
    seedConfirmedEffort($user, 5_000, 1_917, Carbon::today()->subWeek());
    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks($weeks)->subDay()->toDateString()]);
    app(Periodizer::class)->regenerate($user, Carbon::today());

    return $race;
}

it('offers a later race while the longest run falls short and there is still a choice to make', function (): void {
    $race = racePresenterShortRace(8);

    $later = racePresenter()->laterRace($race->user, $race);

    expect(racePresenter()->longestRun($race->user, $race))->not->toBeNull()
        ->and($later)->toMatchArray(['long_run_km' => 10.0])
        ->and(data_get($later, 'race_date'))->toBeGreaterThan($race->race_date->toDateString());
});

it('has a later race worked out in a job when none is ready, and says it is pending', function (): void {
    $race = racePresenterShortRace(8);
    $race->update(['name' => 'another name']);
    Queue::fake();

    expect(racePresenter()->laterRace($race->user, $race))->toBe('pending');
    Queue::assertPushed(PrepareForecastJob::class, fn (PrepareForecastJob $job): bool => $job->userId === $race->user_id);

    app()->call(new PrepareForecastJob($race->user_id)->handle(...));

    expect(racePresenter()->laterRace($race->user, $race))->toMatchArray(['long_run_km' => 10.0]);
});

it('queues nothing for a race the longest run is never held against', function (int $distanceM, bool $increasesHeld): void {
    $race = racePresenterShortRace(8);
    $race->update(['distance_m' => $distanceM]);
    Season::query()->where('user_id', $race->user_id)->update(['increases_held' => $increasesHeld]);
    app()->forgetScopedInstances();
    Queue::fake();

    expect(racePresenter()->laterRace($race->user, $race))->toBeNull()
        ->and(racePresenter()->longestRun($race->user, $race))->toBeNull();
    Queue::assertNothingPushed();
})->with(['a marathon' => [42_195, false], 'a season holding its increases' => [10_000, true]]);

it('keeps the figure and drops the offer once the athlete keeps the date, or race week is here', function (int $weeks, bool $kept): void {
    $race = racePresenterShortRace($weeks);
    $race->update(['date_kept_at' => $kept ? now() : null]);

    $longestRun = nonNull(racePresenter()->longestRun($race->user, $race));

    expect($longestRun['km'])->toBeLessThan(9.0)->and(racePresenter()->laterRace($race->user, $race))->toBeNull();
})->with([[8, true], [1, false]]);

it('has nothing to say about the longest run without a season', function (): void {
    $race = RaceGoal::factory()->create();

    expect(racePresenter()->longestRun($race->user, $race))->toBeNull()
        ->and(racePresenter()->laterRace($race->user, $race))->toBeNull();
});

it('says whether the race still open has been run', function (float $distance, bool $ran): void {
    $race = RaceGoal::factory()->create(['race_date' => Carbon::today()->toDateString(), 'distance_m' => 10_000]);
    ActivityDetail::factory()->for(Activity::factory()->for($race->user)->analyzed()->create())->create(['start_date_local' => Carbon::today()->setTime(7, 0)->toDateTimeString(), 'distance' => $distance]);

    expect(racePresenter()->present($race->user, $race)['ran'])->toBe($ran);
})->with([[10_050.0, true], [5_000.0, false]]);

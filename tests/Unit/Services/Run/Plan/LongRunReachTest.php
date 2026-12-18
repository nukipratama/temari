<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\RaceIntent;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\LongRunReach;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\RaceGoalService;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function reachRace(float $weekKm, int $raceM, int $weeks, int $fiveKSec = 1_917): RaceGoal
{
    $user = User::factory()->create();
    foreach (range(0, 11) as $i) {
        $sunday = Carbon::today()->subDay()->subWeeks($i);
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $sunday->toDateString(), 'distance_km' => $weekKm, 'runs' => 3, 'form_status' => 'optimal']);
        reachRun($user, $sunday, $weekKm * 0.4);
    }
    seedConfirmedEffort($user, 5_000, $fiveKSec, Carbon::today()->subWeek());
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Experienced, 'sessions_per_week' => 3]);
    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks($weeks)->subDay()->toDateString(), 'distance_m' => $raceM, 'goal_time_sec' => (int) round($fiveKSec * ($raceM / 5_000) ** 1.06)]);
    app()->forgetScopedInstances();
    app(Periodizer::class)->regenerate($user, Carbon::today());

    return $race;
}

function reachRun(User $user, Carbon $day, float $km): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['distance' => $km * 1000, 'moving_time' => (int) ($km * 420), 'elapsed_time' => (int) ($km * 420), 'start_date_local' => $day->copy()->setTime(7, 0)]);
}

/** @return array{km: float, tapering: bool}|null */
function reachShortfall(RaceGoal $race): ?array
{
    app()->forgetScopedInstances();

    return app(LongRunReach::class)->shortfall($race->user, app(SeasonService::class)->ensureCurrent($race->user, Carbon::today()), $race, Carbon::today());
}

/** @return array{race_date: string, long_run_km: float}|null */
function reachLaterRace(RaceGoal $race): ?array
{
    app()->forgetScopedInstances();

    return app(LongRunReach::class)->laterRace($race->user, app(SeasonService::class)->ensureCurrent($race->user, Carbon::today()), $race, Carbon::today());
}

it('says how far the long run gets when it falls short of the race', function (): void {
    $short = nonNull(reachShortfall(reachRace(10.0, 10_000, 8)));

    expect($short['km'])->toBeBetween(6.0, 7.0)->and($short['tapering'])->toBeFalse();
});

it('says nothing when the plan gets the runner far enough', function (float $weekKm, int $raceM, int $weeks, int $fiveKSec): void {
    expect(reachShortfall(reachRace($weekKm, $raceM, $weeks, $fiveKSec)))->toBeNull();
})->with([
    'race distance in reach' => [25.0, 10_000, 10, 1_600],
    'within a tenth of it' => [10.0, 5_000, 3, 1_917],
    'a half held at two and a half hours' => [20.0, 21_097, 16, 1_917],
    'a marathon, which never aims for its distance' => [20.0, 42_195, 10, 1_600],
]);

it('is enough at exactly ninety percent of the race', function (float $longestKm, bool $short): void {
    $race = reachRace(40.0, 21_097, 10, 1_200);
    app()->forgetScopedInstances();
    $season = app(SeasonService::class)->ensureCurrent($race->user, Carbon::today());

    expect(app(LongRunReach::class)->shortfall($race->user, $season, $race, Carbon::today(), ['longest_run_km' => $longestKm]) !== null)->toBe($short);
})->with([[18.9, false], [18.8, true]]);

it('counts a longer run from earlier in the season', function (): void {
    $race = reachRace(10.0, 10_000, 10);
    Carbon::setTestNow('2026-11-10 08:00:00');
    reachRun($race->user, Carbon::parse('2026-09-26'), 9.5);

    expect(reachShortfall($race))->toBeNull();
});

it('says nothing while the plan waits for recent runs to be scored', function (): void {
    $race = reachRace(10.0, 10_000, 8);
    app(SeasonService::class)->ensureCurrent($race->user, Carbon::today())->update(['increases_held' => true]);

    expect(reachShortfall($race))->toBeNull();
});

it('says nothing before there is a plan', function (): void {
    $race = reachRace(10.0, 10_000, 8);
    PlannedSession::query()->where('user_id', $race->user_id)->delete();

    expect(reachShortfall($race))->toBeNull();
});

it('knows the taper has started', function (): void {
    expect(nonNull(reachShortfall(reachRace(10.0, 10_000, 2)))['tapering'])->toBeTrue();
});

it('offers a later race day that closes the gap once it is saved', function (int $raceM, int $weeks): void {
    $race = reachRace(10.0, $raceM, $weeks);
    $later = nonNull(reachLaterRace($race));

    app(RaceGoalService::class)->submit($race->user, ['race_date' => $later['race_date'], 'distance_m' => $raceM, 'goal_time_sec' => $race->goal_time_sec], RaceIntent::Update);
    app()->forgetScopedInstances();
    app(Periodizer::class)->regenerate($race->user, Carbon::today());

    expect(Carbon::parse($later['race_date'])->dayOfWeek)->toBe($race->race_date->dayOfWeek)
        ->and(reachShortfall($race->refresh()))->toBeNull();
})->with(['10K' => [10_000, 8], 'half' => [21_097, 8], '10K in the taper' => [10_000, 2]]);

it('aims no further than the two and a half hours the plan allows', function (): void {
    expect(nonNull(reachLaterRace(reachRace(10.0, 21_097, 8)))['long_run_km'])->toBeLessThan(21.0);
});

it('offers no later race when sixteen weeks would not be enough', function (): void {
    expect(reachLaterRace(reachRace(2.0, 21_097, 2, 1_500)))->toBeNull();
});

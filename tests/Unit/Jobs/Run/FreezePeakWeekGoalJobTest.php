<?php

declare(strict_types=1);

use App\Jobs\Run\FreezePeakWeekGoalJob;
use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PhaseSchedule;
use App\Services\Run\Plan\SeasonSummaryBuilder;
use App\Support\Numeric;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function lowVolumeTenKRunner(): User
{
    return forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917);
}

function peakWeekGoal(User $user): SeasonGoal
{
    return SeasonGoal::query()
        ->whereIn('season_id', Season::query()->where('user_id', $user->id)->select('id'))
        ->where('metric', 'season_peak_weekly_km')
        ->sole();
}

function seasonStartPeakKm(User $user): float
{
    $season = Season::query()->where('user_id', $user->id)->sole();

    return round(Numeric::float(collect(app(SeasonSummaryBuilder::class)->plannedWeeks($user, $season))
        ->where('zone', PhaseSchedule::ZONE_BLOCK)
        ->max('planned_km')), 1);
}

/** @param  array<string, float>  $kmByWeek */
function biggestWeekKm(array $kmByWeek): float
{
    return $kmByWeek === [] ? 0.0 : max($kmByWeek);
}

/** @param  array<string, float>  $kmByWeek */
function biggestWeekBeforeRaceKm(array $kmByWeek): float
{
    return biggestWeekKm(array_filter($kmByWeek, static fn (string $monday): bool => $monday < '2026-12-07', ARRAY_FILTER_USE_KEY));
}

it("sizes a low-volume runner's new goal from the forecast's biggest week before race week, which the plan then asks for", function (array $weeksKm): void {
    $user = forecastAthlete(array_values(array_map(Numeric::float(...), $weeksKm)), 3, 10_000, '2026-12-13', 1_917);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);
    $goal = peakWeekGoal($user);
    $asked = forecastFollowed($user, 12);

    expect($goal->target)->toBe(round(biggestWeekBeforeRaceKm($forecast), 1))
        ->and($goal->target)->toBeGreaterThan(seasonStartPeakKm($user))
        ->and($goal->target)->toEqualWithDelta(biggestWeekBeforeRaceKm(array_slice($asked, 1)), 0.1001)
        ->and($goal->target_frozen_at)->not->toBeNull();
})->with([
    'on 10 km a week' => [array_fill(0, 20, 10.0)],
    'back from a break' => [[...array_fill(0, 8, 20.0), ...array_fill(0, 11, 0.0), 6.0, 7.0, 8.0, 8.5, 9.0, 8.0]],
]);

it('keeps the target it was created with when the forecast changes later', function (): void {
    $user = lowVolumeTenKRunner();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $opened = peakWeekGoal($user);
    $openingForecast = forecastFor($user);

    foreach (range(1, 4) as $week) {
        $monday = Carbon::today();
        app(Periodizer::class)->regenerate($user, $monday);
        forecastRunDays($user, $monday, $monday->copy()->addDays(6), 1.4);
        forecastCloseWeek($user, $monday);
    }
    app(Periodizer::class)->regenerate($user, Carbon::today());
    FreezePeakWeekGoalJob::dispatchSync($user->id);

    expect(biggestWeekKm(forecastFor($user)))->toBeGreaterThan(biggestWeekKm($openingForecast) + 1.0)
        ->and(peakWeekGoal($user)->target)->toBe($opened->target)
        ->and(peakWeekGoal($user)->target_frozen_at?->toDateTimeString())->toBe($opened->target_frozen_at?->toDateTimeString());
});

it('resets a goal on its season-start figure exactly once, then holds it through the rest of the block', function (): void {
    $user = lowVolumeTenKRunner();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $seasonStartKm = seasonStartPeakKm($user);
    peakWeekGoal($user)->update(['target' => $seasonStartKm, 'target_frozen_at' => null]);

    $forecast = forecastFor($user);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $reset = peakWeekGoal($user);
    forecastFollowed($user, 3);
    FreezePeakWeekGoalJob::dispatchSync($user->id);

    expect($reset->target)->toBe(round(biggestWeekBeforeRaceKm($forecast), 1))
        ->and($reset->target)->toBeGreaterThan($seasonStartKm)
        ->and(peakWeekGoal($user)->target)->toBe($reset->target);
});

it('leaves a goal already reached on its season-start figure, so it never reopens', function (): void {
    $user = lowVolumeTenKRunner();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $seasonStartKm = seasonStartPeakKm($user);
    peakWeekGoal($user)->update(['target' => $seasonStartKm, 'target_frozen_at' => null]);
    forecastSnapshot($user, Carbon::parse('2026-09-27'), $seasonStartKm, 3);

    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect(peakWeekGoal($user)->target)->toBe($seasonStartKm)
        ->and(peakWeekGoal($user)->target_frozen_at)->not->toBeNull();
});

it('settles on the day it runs, so a job a day late reads race week as the next week', function (): void {
    Queue::fake([FreezePeakWeekGoalJob::class]);
    Carbon::setTestNow('2026-11-29 20:00:00');
    $user = lowVolumeTenKRunner();
    app(Periodizer::class)->regenerate($user, Carbon::today());

    Carbon::setTestNow('2026-11-30 00:30:00');
    app()->call([new FreezePeakWeekGoalJob($user->id), 'handle']);

    expect(SeasonGoal::query()->where('metric', 'season_peak_weekly_km')->exists())->toBeFalse();
});

it('does nothing for an athlete who is gone', function (): void {
    FreezePeakWeekGoalJob::dispatchSync(999_999);

    expect(SeasonGoal::query()->count())->toBe(0);
});

it('is unique per athlete', function (): void {
    expect(new FreezePeakWeekGoalJob(7)->uniqueId())->toBe('7');
});

it('restores a job queued with the planned day it used to carry', function (): void {
    $queued = (string) preg_replace_callback(
        '/:(\d+):\{/',
        fn (array $match): string => ':'.((int) $match[1] + 1).':{s:9:"plannedOn";s:10:"2026-12-19";',
        serialize(new FreezePeakWeekGoalJob(7)),
        1,
    );

    expect($queued)->toContain('plannedOn')
        ->and(unserialize($queued, ['allowed_classes' => [FreezePeakWeekGoalJob::class]]))->toEqual(new FreezePeakWeekGoalJob(7));
});

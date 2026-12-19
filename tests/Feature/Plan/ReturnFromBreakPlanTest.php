<?php

declare(strict_types=1);

use App\Models\ActivityDetail;
use App\Models\Season;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\TrainingBaseline;
use App\Support\Numeric;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

/**
 * The measured low-volume runner fifteen weeks into a break from a 19.8 km level, three runs a week
 * and a 10K on 2027-03-06, on the Monday their return started.
 */
function returningTenKRunner(): User
{
    Carbon::setTestNow('2026-12-14 08:00:00');

    return forecastAthlete([13.4, 7.1, 10.1, 3.2, 16.4, 20.5, 18.1, 22.4, 25.7, 15.2, 18.2, 5.2, 5.0, 0.0, 5.0, 0.0, 5.0, 3.4, 10.0, 10.2, 10.0, 0.0, 7.8, 6.6, 8.5, 16.8], 3, 10_000, '2027-03-06', 1_917);
}

/**
 * Plans each Monday through `$lastMonday`, the first case's race week by default, runs the first week at `$firstWeekKm` and every later one as
 * asked, and reads the level each week planned from.
 *
 * @return array<string, array{level: float, km: float}>
 */
function returnCurve(User $user, float $firstWeekKm, string $lastMonday = '2027-03-01'): array
{
    $curve = [];
    while (Carbon::today()->lte(Carbon::parse($lastMonday))) {
        $monday = Carbon::today();
        app()->forgetScopedInstances();
        app(Periodizer::class)->regenerate($user, $monday);
        $askedKm = round(array_sum(forecastAskedKm($user, $monday, $monday)), 1);
        $curve[$monday->toDateString()] = ['level' => Season::query()->where('user_id', $user->id)->latest('starts_at')->firstOrFail()->levelKm(), 'km' => $askedKm];
        forecastRunDays($user, $monday, $monday->copy()->addDays(6), count($curve) === 1 ? $firstWeekKm / $askedKm : 1.0);
        forecastCloseWeek($user, $monday);
    }

    return $curve;
}

it('climbs the measured runner\'s return by its steps, three weeks each, through race week', function (): void {
    $user = returningTenKRunner();

    $curve = returnCurve($user, 9.8);

    expect(array_column($curve, 'level'))->toBe([8.23, 8.23, 8.23, 9.9, 9.9, 9.9, 13.86, 13.86, 13.86, 16.83, 16.83, 16.83])
        ->and(Season::query()->where('user_id', $user->id)->latest('starts_at')->firstOrFail()->only(['return_level_km', 'return_break_weeks', 'return_step']))
        ->toBe(['return_level_km' => 19.8, 'return_break_weeks' => 15, 'return_step' => 3]);
});

it('ends a goal-less runner\'s return at the level in one step, each run that week within the single-run cap', function (): void {
    Carbon::setTestNow('2026-12-14 08:00:00');
    $user = forecastAthlete([0.0, 1.6, 2.5, 0.0, 5.3, 0.0, 2.0, 0.0, 0.0, 2.4, 0.0, 16.4, 25.8, 31.4, 26.0, 6.6, 28.6, 13.1, 29.3, 5.0, 1.2, 3.7, 11.9, 3.1, 9.7, 4.6], 3, null, null, 1_917);

    $curve = returnCurve($user, 4.6, '2027-02-15');

    $endWeekRuns = ActivityDetail::query()->forUser($user->id)->whereBetween('start_date_local', ['2027-02-15', '2027-02-21 23:59:59'])->get();
    expect(array_column($curve, 'level'))->toBe([8.0, 8.0, 8.0, 12.13, 12.13, 12.13, 18.19, 18.19, 18.19, 24.25])
        ->and($curve['2027-02-15']['km'] / $curve['2027-02-08']['km'])->toBeGreaterThan(1.2)
        ->and($endWeekRuns)->not->toBeEmpty();
    foreach ($endWeekRuns as $run) {
        $longestBeforeM = Numeric::float(ActivityDetail::query()->forUser($user->id)->where('start_date_local', '>=', nonNull($run->start_date_local)->copy()->startOfDay()->subDays(TrainingBaseline::RECENT_RUN_WINDOW_DAYS))->where('start_date_local', '<', nonNull($run->start_date_local)->copy()->startOfDay())->max('distance'));
        expect((float) $run->distance / 1000)->toBeLessThanOrEqual(TrainingBaseline::progressionCapKm($longestBeforeM / 1000));
    }
});

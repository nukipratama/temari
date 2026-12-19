<?php

declare(strict_types=1);

use App\Models\Season;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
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
 * Plans each Monday through race week, runs the first week at `$firstWeekKm` and every later one as
 * asked, and reads the level each week planned from.
 *
 * @return array<string, array{level: float, km: float}>
 */
function returnCurve(User $user, float $firstWeekKm): array
{
    $curve = [];
    while (Carbon::today()->lte(Carbon::parse('2027-03-01'))) {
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

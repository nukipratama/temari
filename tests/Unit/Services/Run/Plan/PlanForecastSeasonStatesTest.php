<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\Season;
use App\Services\Run\Plan\Periodizer;
use App\Support\Numeric;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('matches through a season with no race, up to its last week', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, null, null, 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 12);

    expect($forecast)->toHaveCount(12);
    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 11));
});

it('shows the level rising for an athlete who had been running more than asked', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    foreach (range(1, 2) as $week) {
        $monday = Carbon::today();
        app(Periodizer::class)->regenerate($user, $monday);
        forecastRunDays($user, $monday, $monday->copy()->addDays(6), 1.1);
        forecastCloseWeek($user, $monday);
    }
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $openingKm = Season::query()->where('user_id', $user->id)->sole()->levelKm();
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 10);

    expect(Season::query()->where('user_id', $user->id)->sole()->levelKm())->toBeGreaterThan($openingKm);
    expectForecastHeld(array_slice($asked, 1), $forecast);
});

it('matches from the middle of a week with some of its days run', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917);
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    forecastRunDays($user, $monday, $monday->copy()->addDays(4));
    $forecast = forecastFor($user);
    forecastRunDays($user, $monday->copy()->addDays(5), $monday->copy()->addDays(6));
    forecastCloseWeek($user, $monday);

    expectForecastHeld(forecastFollowed($user, 11), $forecast);
});

it('keeps the days the athlete moved or skipped', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $next = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', ['2026-09-28', '2026-10-04'])->orderBy('date')->get();
    $easy = nonNull($next->first(fn (PlannedSession $row): bool => $row->session_type === SessionType::Easy));
    $rest = nonNull($next->first(fn (PlannedSession $row): bool => $row->session_type === SessionType::Rest));
    $easy->update(['session_type' => SessionType::Rest, 'pinned' => true]);
    $rest->update(['session_type' => SessionType::Easy, 'pinned' => true, 'skipped' => true]);
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 4);

    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 3));
});

it('matches the easier week that follows a mostly missed one', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    Carbon::setTestNow('2026-09-27 08:00:00');
    $forecast = forecastFor($user);
    forecastRunDays($user, Carbon::today(), Carbon::today());
    forecastCloseWeek($user, $monday);

    expectForecastHeld(forecastFollowed($user, 3), array_slice($forecast, 0, 3));
});

it('holds a comeback at its step after a week with a skipped long run', function (): void {
    $user = forecastAthlete([...array_fill(0, 14, 50.0), ...array_fill(0, 10, 12.0)], 3, null, null);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', ['2026-10-05', '2026-10-11'])->where('session_type', SessionType::Long)->sole()->update(['skipped' => true]);
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 6);

    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 5));
});

it('does not count a day already missed this week as run', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $followed = forecastFor($user);
    Carbon::setTestNow('2026-09-27 08:00:00');

    expect(Numeric::float(array_first(forecastFor($user))))->toBeLessThan(Numeric::float(array_first($followed)));
});

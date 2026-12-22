<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\NotificationPreference;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Weather\OpenMeteoClient;
use App\Services\Weather\TodayRunForecast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Http::preventStrayRequests();
    Carbon::setTestNow('2026-06-03 05:00:00');
});

afterEach(fn () => Carbon::setTestNow());

/** An athlete with a run planned today and five past GPS runs at the given time. */
function athleteRunningAt(string $time = '06:00:00', SessionType $today = SessionType::Easy): User
{
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => '2026-06-03', 'session_type' => $today, 'skipped' => false]);
    foreach (range(1, 5) as $daysAgo) {
        pastStart($user, $daysAgo, -6.2, 106.8, $time);
    }

    return $user;
}

function pastStart(User $user, int $daysAgo, ?float $lat, ?float $lng, string $time = '06:00:00'): void
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-06-03 '.$time)->subDays($daysAgo),
        'start_lat' => $lat,
        'start_lng' => $lng,
    ]);
}

/** A forecast raining from the given hour until two hours later. */
function forecastRainAt(int $hour): void
{
    $dry = ['rain_pct' => 5.0, 'rain_mm' => 0.0, 'feels_c' => 31.0, 'usual_feels_c' => 31.0];
    $wet = [...$dry, 'rain_pct' => 90.0, 'rain_mm' => 3.0];
    $hours = array_replace(array_fill(0, 24, $dry), [$hour => $wet, $hour + 1 => $wet]);

    $client = Mockery::mock(OpenMeteoClient::class);
    $client->shouldReceive('fetchDayAhead')->andReturn($hours);
    app()->instance(OpenMeteoClient::class, $client);
}

function refreshedLine(User $user): ?string
{
    app(TodayRunForecast::class)->refresh($user);

    return app(TodayRunForecast::class)->lineFor($user)['line'] ?? null;
}

it('gives the line for the usual hour from a forecast fetched ahead', function (): void {
    forecastRainAt(6);

    expect(refreshedLine(athleteRunningAt()))->toBe('rain likely at 6 am, dry by 8 am');
});

it('takes the hour after a chosen briefing time over past starts', function (): void {
    forecastRainAt(18);
    $user = athleteRunningAt();
    NotificationPreference::factory()->for($user)->create(['briefing_push_minute' => 17 * 60]);

    expect(refreshedLine($user))->toBe('rain likely at 6 pm, dry by 8 pm');
});

it('rounds the usual start to the nearest hour', function (string $start, ?string $line): void {
    forecastRainAt(6);

    expect(refreshedLine(athleteRunningAt($start)))->toBe($line);
})->with([
    ['05:45:00', 'rain likely at 6 am, dry by 8 am'],
    ['06:29:00', 'rain likely at 6 am, dry by 8 am'],
    ['04:15:00', null],
]);

it('stays quiet without a forecast, and never fetches one to answer', function (): void {
    expect(app(TodayRunForecast::class)->lineFor(athleteRunningAt()))->toBeNull();
    Http::assertNothingSent();
});

it('stays quiet on a day with no run ahead', function (SessionType $session): void {
    forecastRainAt(6);

    expect(refreshedLine(athleteRunningAt(today: $session)))->toBeNull();
})->with([SessionType::Rest, SessionType::Race]);

it('stays quiet with no plan and on a skipped day', function (): void {
    forecastRainAt(6);
    $planless = athleteRunningAt();
    PlannedSession::query()->whereBelongsTo($planless)->delete();
    $skipped = athleteRunningAt();
    PlannedSession::query()->whereBelongsTo($skipped)->update(['skipped' => true]);

    expect(refreshedLine($planless))->toBeNull()
        ->and(refreshedLine($skipped))->toBeNull();
});

it('goes once today\'s run is in', function (): void {
    forecastRainAt(6);
    $user = athleteRunningAt();
    expect(refreshedLine($user))->not->toBeNull();

    pastStart($user, 0, -6.2, 106.8, '04:30:00');

    expect(app(TodayRunForecast::class)->lineFor($user))->toBeNull();
});

it('goes once its hours have passed', function (string $now, bool $shown): void {
    forecastRainAt(6);
    $user = athleteRunningAt();
    app(TodayRunForecast::class)->refresh($user);
    Carbon::setTestNow($now);

    expect(app(TodayRunForecast::class)->lineFor($user) !== null)->toBe($shown);
})->with([
    ['2026-06-03 07:59:00', true],
    ['2026-06-03 08:00:00', false],
    ['2026-06-04 05:00:00', false],
]);

it('asks for the middle of the last five starts, so one run elsewhere does not move it', function (): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => '2026-06-03', 'session_type' => SessionType::Easy, 'skipped' => false]);
    foreach ([[1, 1.0, 100.0], [2, -6.21, 106.81], [3, -6.2, 106.8], [4, null, null], [5, -6.22, 106.82], [6, -6.2, 106.8], [7, 50.0, 10.0]] as [$daysAgo, $lat, $lng]) {
        pastStart($user, $daysAgo, $lat, $lng);
    }
    $this->mock(OpenMeteoClient::class)->shouldReceive('fetchDayAhead')->once()
        ->withArgs(fn (float $lat, float $lng): bool => $lat === -6.2 && $lng === 106.8)
        ->andReturnNull();

    app(TodayRunForecast::class)->refresh($user);
});

it('keeps the last forecast when a later fetch comes back empty', function (): void {
    $hours = array_fill(0, 24, ['rain_pct' => 90.0, 'rain_mm' => 3.0, 'feels_c' => 31.0, 'usual_feels_c' => 31.0]);
    $this->mock(OpenMeteoClient::class)->shouldReceive('fetchDayAhead')->twice()->andReturn($hours, null);
    $user = athleteRunningAt();

    expect(refreshedLine($user))->toBe('rain likely at 6 am')
        ->and(refreshedLine($user))->toBe('rain likely at 6 am');
});

it('sends nothing for an athlete who needs no forecast', function (Closure $athlete): void {
    $this->mock(OpenMeteoClient::class)->shouldNotReceive('fetchDayAhead');

    app(TodayRunForecast::class)->refresh($athlete());
})->with([
    'rest day' => [fn (): User => athleteRunningAt(today: SessionType::Rest)],
    'already ran' => [function (): User {
        $user = athleteRunningAt();
        pastStart($user, 0, -6.2, 106.8, '04:30:00');

        return $user;
    }],
    'usual hour gone' => [fn (): User => athleteRunningAt('04:00:00')],
    'no GPS runs' => [function (): User {
        $user = athleteRunningAt();
        ActivityDetail::query()->update(['start_lat' => null, 'start_lng' => null]);

        return $user;
    }],
    'demo account' => [function (): User {
        $user = athleteRunningAt();
        $user->update(['is_demo' => true]);

        return $user;
    }],
]);

it('shows the demo account a fixed example on any day it has a run, without a request', function (): void {
    $user = athleteRunningAt();
    $user->update(['is_demo' => true]);
    pastStart($user, 0, -6.2, 106.8, '04:30:00');
    Carbon::setTestNow('2026-06-03 20:00:00');

    expect(app(TodayRunForecast::class)->lineFor($user))->toBe(['kind' => 'rain', 'line' => 'rain likely at 6 am, dry by 8 am']);

    PlannedSession::query()->whereBelongsTo($user)->update(['session_type' => SessionType::Rest]);

    expect(app(TodayRunForecast::class)->lineFor($user))->toBeNull();
    Http::assertNothingSent();
});

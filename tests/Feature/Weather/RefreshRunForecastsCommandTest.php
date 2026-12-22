<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Exceptions\Weather\OpenMeteoUnavailableException;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Weather\TodayRunForecast;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function plannedToday(bool $demo = false): User
{
    $user = User::factory()->create(['is_demo' => $demo]);
    PlannedSession::factory()->for($user)->create(['date' => today()->toDateString(), 'session_type' => SessionType::Easy, 'skipped' => false]);

    return $user;
}

it('refreshes every athlete with a session today, and never the demo account', function (): void {
    $planned = [plannedToday()->id, plannedToday()->id];
    plannedToday(demo: true);
    User::factory()->create();

    $refreshed = [];
    $this->mock(TodayRunForecast::class)->shouldReceive('refresh')->andReturnUsing(function (User $user) use (&$refreshed): void {
        $refreshed[] = $user->id;
    });

    $this->artisan('weather:refresh-forecasts')->assertSuccessful();

    expect($refreshed)->toBe($planned);
});

it('stops at the first athlete when Open-Meteo is unavailable', function (): void {
    plannedToday();
    plannedToday();
    $this->mock(TodayRunForecast::class)->shouldReceive('refresh')->once()
        ->andThrow(new OpenMeteoUnavailableException('open-meteo rate limited (429)'));

    $this->artisan('weather:refresh-forecasts')
        ->expectsOutputToContain('Stopped early, Open-Meteo is unavailable: open-meteo rate limited (429)')
        ->assertSuccessful();
});

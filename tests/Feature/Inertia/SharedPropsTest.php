<?php

declare(strict_types=1);

use App\Models\RunnerProfile;
use App\Models\StravaConnection;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Services\AI\GatewayBudgetPause;
use App\Services\Inertia\SharedProps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/** @return array<string, mixed> */
function sharedPropsFor(?User $user): array
{
    $request = Request::create('/');
    $request->setUserResolver(fn (): ?User => $user);

    return app(SharedProps::class)->forRequest($request);
}

/** @param  array<string, mixed>  $props */
function resolvedSharedProp(array $props, string $key): mixed
{
    $prop = $props[$key];

    return $prop instanceof Closure ? $prop() : throw new InvalidArgumentException("Shared prop {$key} is not a closure.");
}

it('shares every documented key on every response', function (): void {
    expect(array_keys(sharedPropsFor(User::factory()->create())))->toBe([
        'auth',
        'flash',
        'demoLoginEnabled',
        'webPushPublicKey',
        'today',
        'planRecalibration',
        'activeRace',
        'stravaSync',
        'stravaPaused',
        'hrZonesChangedAt',
        'stravaZoneScopeMissing',
        'unreadNotifications',
        'aiPaused',
        'aiPauseRetriesFailed',
        'aiCatchingUp',
    ]);
});

it('keeps every derived prop a closure so a partial reload can skip it', function (): void {
    $props = sharedPropsFor(User::factory()->create());

    foreach ([
        'planRecalibration',
        'stravaSync',
        'activeRace', 'hrZonesChangedAt', 'unreadNotifications',
        'stravaZoneScopeMissing', 'aiPaused', 'aiCatchingUp', 'stravaPaused',
    ] as $key) {
        expect($props[$key])->toBeInstanceOf(Closure::class);
    }
});

it('exposes the signed-in user in the auth block', function (): void {
    $user = User::factory()->create(['name' => 'Nuki Pratama']);

    expect(arrayOf(sharedPropsFor($user)['auth'])['user'])->toMatchArray([
        'id' => $user->id,
        'name' => 'Nuki Pratama',
        'is_demo' => false,
    ]);
});

it('shares the server calendar day in the app timezone, not the UTC date', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-10-02 23:30', 'Asia/Jakarta'));
    expect(sharedPropsFor(null)['today'])->toBe('2026-10-02');

    Carbon::setTestNow(Carbon::parse('2026-10-03 00:10', 'Asia/Jakarta'));
    expect(sharedPropsFor(null)['today'])->toBe('2026-10-03')
        ->and(Carbon::now('UTC')->toDateString())->toBe('2026-10-02');
});

it('answers with safe guest defaults when nobody is signed in', function (): void {
    $props = sharedPropsFor(null);

    expect(arrayOf($props['auth'])['user'])->toBeNull()
        ->and(resolvedSharedProp($props, 'stravaSync'))->toBe(['state' => 'disconnected', 'last_synced_at' => null])
        ->and(resolvedSharedProp($props, 'activeRace'))->toBeNull()
        ->and(resolvedSharedProp($props, 'hrZonesChangedAt'))->toBeNull()
        ->and(resolvedSharedProp($props, 'unreadNotifications'))->toBe(0)
        ->and(resolvedSharedProp($props, 'stravaZoneScopeMissing'))->toBeFalse()
        ->and(resolvedSharedProp($props, 'aiPaused'))->toBeFalse()
        ->and(resolvedSharedProp($props, 'aiCatchingUp'))->toBeFalse();
});

it('loads none of the auth user relations when no prop asks for them', function (): void {
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create();
    TelegramConnection::factory()->for($user)->create();
    RunnerProfile::factory()->for($user)->create();

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $props = sharedPropsFor($user);

    expect(arrayOf(arrayOf($props['auth'])['user'])['id'])->toBe($user->id)
        ->and($queries)->toBe(0)
        ->and($user->relationLoaded('telegramConnection'))->toBeFalse()
        ->and($user->relationLoaded('runnerProfile'))->toBeFalse()
        ->and($user->relationLoaded('stravaConnection'))->toBeFalse();
});

it('runs no queries at all for a guest request', function (): void {
    $props = sharedPropsFor(null);
    // EnforceMaintenanceMode has already loaded the flag before props resolve.
    app()->isDownForMaintenance();

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    foreach ($props as $key => $prop) {
        if ($key !== 'flash' && $prop instanceof Closure) {
            $prop();
        }
    }

    expect($queries)->toBe(0);
});

// HandleInertiaRequests resolves every shared prop on a full page load, which
// reaches the gateway budget pause; reading it must never make an outbound call.
it('reports the gateway budget pause without an outbound call', function (): void {
    $user = User::factory()->create();
    app(GatewayBudgetPause::class)->trip();

    Http::fake();

    $props = sharedPropsFor($user);

    expect(resolvedSharedProp($props, 'aiPaused'))->toBeTrue();
    Http::assertNothingSent();
});

<?php

declare(strict_types=1);

use App\Services\AI\GatewayBudgetPause;
use App\Support\Config\AppConfig;
use App\Support\Config\AppConfigKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function gatewayBudgetPause(): GatewayBudgetPause
{
    return new GatewayBudgetPause(new AppConfig());
}

afterEach(function (): void {
    Carbon::setTestNow();
});

it('starts lifted', function (): void {
    expect(gatewayBudgetPause()->isTripped())->toBeFalse()
        ->and(gatewayBudgetPause()->trippedAt())->toBeNull();
});

it('reports true only on the transition into tripped', function (): void {
    Carbon::setTestNow('2026-12-01 09:30:00');
    $pause = gatewayBudgetPause();

    expect($pause->trip())->toBeTrue()
        ->and($pause->trip())->toBeFalse()
        ->and($pause->isTripped())->toBeTrue()
        ->and($pause->trippedAt())->toBe(Carbon::now()->toIso8601String());
});

it('keeps the first trip time when it is refused again', function (): void {
    Carbon::setTestNow('2026-12-01 09:30:00');
    gatewayBudgetPause()->trip();

    Carbon::setTestNow('2026-12-01 10:30:00');
    gatewayBudgetPause()->trip();

    expect(gatewayBudgetPause()->trippedAt())->toBe(Carbon::parse('2026-12-01 09:30:00')->toIso8601String());
});

it('persists the trip in app_config, so a fresh process sees it', function (): void {
    gatewayBudgetPause()->trip();
    Cache::flush();

    expect(gatewayBudgetPause()->isTripped())->toBeTrue()
        ->and(DB::table('app_config')->where('key', AppConfigKey::AiGatewayBudgetTrippedAt->value)->exists())->toBeTrue();
});

it('re-reads the stored state before tripping, so a worker with a stale cache does not trip twice', function (): void {
    gatewayBudgetPause()->trip();
    Cache::put(AppConfigKey::AiGatewayBudgetTrippedAt->cacheKey(), ['__config' => null], AppConfig::CACHE_TTL_SECONDS);

    expect(gatewayBudgetPause()->trip())->toBeFalse();
});

it('lifts, and the next refusal trips it again', function (): void {
    $pause = gatewayBudgetPause();
    $pause->trip();

    $pause->lift();
    Cache::flush();

    expect($pause->isTripped())->toBeFalse()
        ->and($pause->trippedAt())->toBeNull()
        ->and($pause->trip())->toBeTrue();
});

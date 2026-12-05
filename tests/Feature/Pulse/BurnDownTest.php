<?php

declare(strict_types=1);

use App\Services\Strava\StravaClient;
use App\Livewire\Pulse\BurnDown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('renders the Strava budgets and no LLM spend bar, since tokengate holds that budget', function (): void {
    Livewire::test(BurnDown::class)
        ->assertOk()
        ->assertDontSee('LLM spend today')
        ->assertSee('Strava reads, 15 min')
        ->assertSee('Strava reads, today');
});

it('counts the shared Strava read budget as spent, not as remaining', function (): void {
    for ($i = 0; $i < 5; $i++) {
        RateLimiter::hit(StravaClient::rateLimitKey('15min'), 900);
    }

    Livewire::test(BurnDown::class)
        ->assertOk()
        ->assertSee('2.5% spent');
});

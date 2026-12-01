<?php

declare(strict_types=1);

use App\Models\WeeklySnapshot;
use App\Services\AI\AzureConfigCircuitBreaker;
use App\Services\AI\GatewayBudgetPause;
use App\Services\AI\NarrationGate;
use App\Support\Config\AppConfig;
use App\Support\Config\AppConfigKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function narrationGate(): NarrationGate
{
    return app(NarrationGate::class);
}

it('binds NarrationGate as scoped, so a leaked withoutDispatching() flag ends with its request', function (): void {
    $gate = narrationGate();

    expect(app(NarrationGate::class))->toBe($gate);

    app()->forgetScopedInstances();

    expect(app(NarrationGate::class))->not->toBe($gate);
});

it('never reports a spent athlete as a global pause, since nothing shared has stopped', function (): void {
    $snap = WeeklySnapshot::factory()->create();
    breachTheCeilingFor($snap->user_id);

    expect(narrationGate()->generationPaused($snap->user_id))->toBeTrue()
        ->and(narrationGate()->generationPaused())->toBeFalse()
        ->and(narrationGate()->pauseReason())->toBeNull();
});

it('reports the gateway budget pause as a genuine global pause, under the cost-ceiling reason', function (): void {
    $snap = WeeklySnapshot::factory()->create();
    tripTheGatewayBudget();

    expect(narrationGate()->generationPaused())->toBeTrue()
        ->and(narrationGate()->generationPaused($snap->user_id))->toBeTrue()
        ->and(narrationGate()->costCeilingDegraded($snap->user_id))->toBeTrue()
        ->and(narrationGate()->pauseReason())->toBe('cost_ceiling');
});

it('resumes generation once the gateway budget pause lifts', function (): void {
    tripTheGatewayBudget();
    app(GatewayBudgetPause::class)->lift();

    expect(narrationGate()->generationPaused())->toBeFalse()
        ->and(narrationGate()->pauseReason())->toBeNull();
});

it('never pauses everyone on temari\'s own count of app-wide spend', function (): void {
    $snap = WeeklySnapshot::factory()->create();
    config(['azure_openai.daily_cost_ceiling_per_user' => 1_000.0]);
    spend($snap->user_id, 500.00);

    expect(narrationGate()->generationPaused())->toBeFalse()
        ->and(narrationGate()->pauseReason())->toBeNull();
});

it('pauses generation and reports the config reason when the config breaker is tripped', function (): void {
    // Configured (not blank) so the reason is "config", not "unconfigured".
    config(['azure_openai.uri' => 'https://x.openai.azure.com/x', 'azure_openai.api_key' => 'wrong-key']);

    $breaker = app(AzureConfigCircuitBreaker::class);
    for ($i = 0; $i < 3; $i++) {
        $breaker->recordFailure();
    }

    expect(narrationGate()->generationPaused())->toBeTrue()
        ->and(narrationGate()->pauseReason())->toBe('config');
});

it('resumes generation for free once the config breaker resets (env fixed)', function (): void {
    config(['azure_openai.uri' => 'https://x.openai.azure.com/x', 'azure_openai.api_key' => 'fixed-key']);

    $breaker = app(AzureConfigCircuitBreaker::class);
    for ($i = 0; $i < 3; $i++) {
        $breaker->recordFailure();
    }
    expect(narrationGate()->generationPaused())->toBeTrue();

    // A successful probe (or an operator reset) closes the breaker; self-heal's
    // generationPaused() gate then clears and dispatch resumes.
    $breaker->reset();

    expect(narrationGate()->generationPaused())->toBeFalse()
        ->and(narrationGate()->pauseReason())->toBeNull();
});

it('names a reason for every stop that pauses generation', function (Closure $stop, string $reason): void {
    $stop();

    expect(narrationGate()->generationPaused())->toBeTrue()
        ->and(narrationGate()->pauseReason())->toBe($reason);
})->with([
    'kill switch off' => [
        fn () => app(AppConfig::class)->set(AppConfigKey::AiEnabled, false),
        'kill_switch',
    ],
    'auto-dispatch env switch off' => [
        fn () => config(['ai.auto_dispatch' => false]),
        'auto_dispatch',
    ],
    'azure unconfigured' => [
        fn () => config(['azure_openai.uri' => '', 'azure_openai.api_key' => '']),
        'unconfigured',
    ],
]);

it('reads the breaker without consuming its half-open probe when only reporting', function (): void {
    $breaker = app(AzureConfigCircuitBreaker::class);
    for ($i = 0; $i < 3; $i++) {
        $breaker->recordFailure();
    }
    Carbon::setTestNow(Carbon::now()->addHour());

    expect(narrationGate()->pauseReason())->toBeNull()
        ->and($breaker->state())->toBe(AzureConfigCircuitBreaker::STATE_OPEN);

    expect(narrationGate()->generationPaused())->toBeFalse()
        ->and($breaker->state())->toBe(AzureConfigCircuitBreaker::STATE_HALF_OPEN);

    Carbon::setTestNow();
});

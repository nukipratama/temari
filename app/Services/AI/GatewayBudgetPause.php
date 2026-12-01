<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Support\Config\AppConfig;
use App\Support\Config\AppConfigKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The app-wide narration pause tokengate's key budget imposes: tripped when the gateway refuses a
 * call because the budget is spent, lifted by ai:self-heal once a probe call is answered. State is
 * durable (app_config), like {@see AzureConfigCircuitBreaker}.
 */
class GatewayBudgetPause
{
    private const string LOCK_KEY = 'ai-gateway-budget-pause';

    private const int LOCK_SECONDS = 5;

    public function __construct(private readonly AppConfig $config)
    {
    }

    /**
     * Trip the pause, returning true only for the call that moved it from lifted to tripped, so
     * concurrent refusals raise one alert between them.
     */
    public function trip(): bool
    {
        $tripped = false;

        Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS)->block(self::LOCK_SECONDS, function () use (&$tripped): void {
            $this->config->forget(AppConfigKey::AiGatewayBudgetTrippedAt);

            if ($this->isTripped()) {
                return;
            }

            $this->config->set(AppConfigKey::AiGatewayBudgetTrippedAt, Carbon::now()->toIso8601String());
            $tripped = true;
        });

        return $tripped;
    }

    public function isTripped(): bool
    {
        return $this->trippedAt() !== null;
    }

    /** When the pause tripped, as an ISO-8601 string, or null while lifted. */
    public function trippedAt(): ?string
    {
        $trippedAt = $this->config->get(AppConfigKey::AiGatewayBudgetTrippedAt);

        return is_string($trippedAt) ? $trippedAt : null;
    }

    public function lift(): void
    {
        $this->config->set(AppConfigKey::AiGatewayBudgetTrippedAt, null);
    }
}

<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PlanSettled;
use App\Jobs\Run\PrepareForecastJob;

/** Has the forecast ready for the plan just written. */
final readonly class PrepareForecastOnPlanSettled
{
    public function handle(PlanSettled $event): void
    {
        PrepareForecastJob::dispatch($event->userId);
    }
}

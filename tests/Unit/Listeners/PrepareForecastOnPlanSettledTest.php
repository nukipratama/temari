<?php

declare(strict_types=1);

use App\Events\PlanSettled;
use App\Jobs\Run\PrepareForecastJob;
use Illuminate\Support\Facades\Queue;

it('has the forecast prepared for the athlete whose plan settled', function (): void {
    Queue::fake();

    PlanSettled::dispatch(7);

    Queue::assertPushed(PrepareForecastJob::class, fn (PrepareForecastJob $job): bool => $job->userId === 7);
});

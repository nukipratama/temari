<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\ActivityIngested;
use App\Jobs\Run\PrepareForecastJob;
use App\Models\Activity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\DebounceFor;

/** Has the forecast ready again once an athlete's latest imports have settled into their plan, weeks and run rows. */
#[DebounceFor(self::SETTLE_SECONDS)]
final readonly class PrepareForecastOnRunImported implements ShouldQueue
{
    public const int SETTLE_SECONDS = 120;

    public function debounceId(ActivityIngested $event): string
    {
        return (string) $this->athleteId($event);
    }

    public function handle(ActivityIngested $event): void
    {
        $athleteId = $this->athleteId($event);
        if ($athleteId !== null) {
            PrepareForecastJob::dispatch($athleteId);
        }
    }

    private function athleteId(ActivityIngested $event): ?int
    {
        return Activity::query()->find($event->activityId, ['id', 'user_id'])?->user_id;
    }
}

<?php

declare(strict_types=1);

namespace App\Jobs\Run;

use App\Models\Activity;
use App\Services\Run\Story\RouteMatchRecorder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

#[Backoff([30, 120])]
#[Tries(3)]
#[Timeout(60)]
final class MatchRouteJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $activityId)
    {
    }

    public function handle(RouteMatchRecorder $recorder): void
    {
        $activity = Activity::query()->find($this->activityId);
        if ($activity !== null) {
            $recorder->record($activity);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Run\Plan;

use App\Models\ActivityDetail;
use Illuminate\Support\Carbon;

/**
 * The median moving pace, in seconds per kilometre, of the runs of a
 * kilometre or more in the `$days` before `$asOf`'s day. Null with no such run.
 */
class ResolveRecentEasyPaceAction
{
    private const float MIN_RUN_METERS = 1000.0;

    /** @var array<string, float|null> */
    private array $memo = [];

    public function __invoke(int $userId, Carbon $asOf, int $days): ?float
    {
        $key = $userId.'|'.$asOf->toDateString().'|'.$days;

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        $paces = ActivityDetail::query()
            ->forUser($userId)
            ->where('start_date_local', '>=', $asOf->copy()->subDays($days)->startOfDay())
            ->where('start_date_local', '<', $asOf->copy()->startOfDay())
            ->where('distance', '>=', self::MIN_RUN_METERS)
            ->where('moving_time', '>', 0)
            ->get(['activity_details.distance', 'activity_details.moving_time'])
            ->map(static fn (ActivityDetail $run): float => (float) $run->moving_time / (float) $run->distance * 1000);

        return $this->memo[$key] = $paces->isEmpty() ? null : (float) $paces->median();
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}

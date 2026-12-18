<?php

declare(strict_types=1);

namespace App\Jobs\Run;

use App\Models\Season;
use App\Models\User;
use App\Services\Run\Plan\PlanForecast;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Carbon;

/**
 * Sizes the season's peak-week goal from the forecast, off the request that wrote the plan:
 * the forecast plans every week ahead and is too slow for a page load. The season is settled
 * first on the day that plan was written for, as a Plan page load settles it before showing the forecast.
 */
#[Tries(3)]
#[Backoff([30, 120])]
#[Timeout(120)]
#[UniqueFor(3600)]
final class FreezePeakWeekGoalJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $userId,
        public readonly string $plannedOn,
    ) {
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(SeasonService $seasons, PlanForecast $forecast): void
    {
        $user = User::query()->find($this->userId);
        if ($user === null) {
            return;
        }

        $today = Carbon::parse($this->plannedOn);
        $seasons->ensureCurrent($user, $today);
        $season = $seasons->awaitingPeakWeekTarget($user, $today);
        $following = $season instanceof Season ? $forecast->following($user, $season, $today) : null;
        if ($season instanceof Season && $following !== null) {
            $seasons->freezePeakWeekGoal($season, $following['km_by_week']);
        }
    }
}

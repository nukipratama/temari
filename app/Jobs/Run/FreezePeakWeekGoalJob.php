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

/** Settles the season on the day the plan was written for, then sizes its peak-week goal from the forecast. */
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
        if (! $season instanceof Season) {
            return;
        }

        $following = $forecast->following($user, $season, $today);
        if ($following !== null) {
            $seasons->freezePeakWeekGoal($season, $following['km_by_week']);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Jobs\Run;

use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Services\Run\Plan\ForecastStore;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Carbon;

/** Works out what the Plan and Race pages ask of the forecast before they ask, as the plan toward the race now stands. */
#[Tries(3)]
#[Backoff([30, 120])]
#[Timeout(60)]
#[UniqueFor(60)]
final class PrepareForecastJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $userId,
    ) {
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(SeasonService $seasons, ForecastStore $forecasts): void
    {
        $user = User::query()->find($this->userId);
        $race = RaceGoal::query()->where('user_id', $this->userId)->active()->first();
        if ($user === null || $race === null) {
            return;
        }

        $today = Carbon::today();
        $season = $seasons->peekCurrent($user, $today);
        if ($season instanceof Season) {
            $forecasts->prepare($user, $season, $race, $today);
        }
    }
}

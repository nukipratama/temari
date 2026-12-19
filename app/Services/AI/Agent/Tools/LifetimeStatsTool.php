<?php

declare(strict_types=1);

namespace App\Services\AI\Agent\Tools;

use Illuminate\Support\Collection;
use App\Models\ActivityDetail;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Ingest\HydrationBacklog;
use App\Services\Run\LifetimeStats;
use Illuminate\Support\Carbon;

/**
 * Everything the profile voice knows about a runner's whole history.
 */
final class LifetimeStatsTool extends UserTool
{
    private const int FAVORITE_TIME_WINDOW_DAYS = 90;

    public function __construct(
        User $user,
        Carbon $asOf,
        private readonly LifetimeStats $lifetimeStats,
    ) {
        parent::__construct($user, $asOf);
    }

    public function name(): string
    {
        return 'get_lifetime_stats';
    }

    public function description(): string
    {
        return "The user's whole running history: name, total runs and km, longest run, how many "
            .'months they\'ve been running, PR count, weekly streak, favorite_time (the part of the day they have run '
            .'in most over the last '.self::FAVORITE_TIME_WINDOW_DAYS.' days, null with no run in that window), '
            ."whether Strava's connected, and the latest load_balance. Start here. If history_loading "
            .'is true, their history is still being imported and load_balance is withheld rather than '
            .'read off a partial past.';
    }

    /** @return array<string, mixed> */
    public function handle(array $arguments): array
    {
        // The cached aggregate /calendar also reads, so the two surfaces cannot drift.
        $lifetime = $this->lifetimeStats->forUser($this->user);
        $firstRunAt = $lifetime['first_run_at'];
        // History still hydrating from a fresh connect: withhold the latest
        // form reading — see docs/decisions/history-narrates-on-demand.md.
        $historyLoading = app(HydrationBacklog::class)->awaitsFullHydration($this->user->id);

        return [
            'name' => $this->user->first_name ?? $this->user->name,
            'total_runs' => $lifetime['total_runs'],
            'total_km' => $lifetime['total_km'],
            'longest_run_km' => $lifetime['longest_km'],
            'months_running' => $firstRunAt !== null
                ? (int) Carbon::parse($firstRunAt)->diffInMonths($this->asOf)
                : null,
            'pr_count' => PersonalRecord::query()->where('user_id', $this->user->id)->count(),
            'weekly_streak' => WeeklySnapshot::consecutiveWeekStreak($this->user->id),
            'favorite_time' => $this->favoriteTimeBucket(),
            'strava_connected' => $this->user->stravaConnection !== null,
            'load_balance' => $historyLoading ? null : WeeklySnapshot::latestFormStatus($this->user->id)?->loadBalance()->value,
            ...($historyLoading ? ['history_loading' => true] : []),
        ];
    }

    /**
     * Which part of the day the runner has run in most over the window, or null
     * when the window holds no timestamped run.
     */
    private function favoriteTimeBucket(): ?string
    {
        /** @var Collection<int, int|string> $byHour */
        $byHour = ActivityDetail::query()
            ->whereHas('activity', fn ($query) => $query->where('user_id', $this->user->id))
            ->whereNotNull('start_date_local')
            ->where('start_date_local', '>=', $this->asOf->copy()->subDays(self::FAVORITE_TIME_WINDOW_DAYS)->startOfDay())
            ->where('start_date_local', '<=', $this->asOf)
            ->selectRaw('HOUR(start_date_local) AS h, COUNT(*) AS c')
            ->groupBy('h')
            ->pluck('c', 'h');

        if ($byHour->isEmpty()) {
            return null;
        }

        $buckets = ['morning' => 0, 'midday' => 0, 'evening' => 0, 'night' => 0];
        foreach ($byHour as $hour => $count) {
            $buckets[self::timeBucket((int) $hour)] += (int) $count;
        }

        return array_keys($buckets, max($buckets))[0];
    }

    private static function timeBucket(int $hour): string
    {
        return match (true) {
            $hour >= 4 && $hour < 10 => 'morning',
            $hour >= 10 && $hour < 15 => 'midday',
            $hour >= 15 && $hour < 19 => 'evening',
            default => 'night',
        };
    }
}

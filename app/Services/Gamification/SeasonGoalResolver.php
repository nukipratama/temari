<?php

declare(strict_types=1);

namespace App\Services\Gamification;

use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\User;
use App\Services\Run\Metrics\TrainingLoad;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Resolves a {@see Season}'s {@see SeasonGoal} rows to live
 * `current` values by reading each goal's `metric` string against one
 * season's {@see SeasonGamificationContext}.
 */
readonly class SeasonGoalResolver
{
    public const string RACE_GOAL_METRIC = 'season_race_goal_met';

    public function __construct(
        private TrainingLoad $trainingLoad,
        private ResolvePlannedSessionsAction $plannedSessions,
    ) {
    }

    /**
     * The season's goals in a fixed order, without the race-time goal: that is a result, which the race itself states.
     *
     * @param  SeasonGamificationContext|null  $ctx  Pass a pre-built context when the caller already holds one, to avoid resolving it twice.
     * @return list<array{id: int, title: string, current: int|float, target: int|float, unit: string, is_completed: bool}>
     */
    public function forSeason(User $user, Season $season, ?SeasonGamificationContext $ctx = null, ?Carbon $today = null): array
    {
        $goals = $season->goals->reject(static fn (SeasonGoal $goal): bool => $goal->metric === self::RACE_GOAL_METRIC);
        $ctx ??= SeasonGamificationContext::forSeason(
            $user,
            $season,
            ($today ?? Carbon::today())->copy()->startOfDay(),
            $this->trainingLoad,
            array_values($goals->map(static fn (SeasonGoal $goal): string => $goal->metric)->all()),
            ($this->plannedSessions)($user->id, $season->starts_at->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), $season->ends_at->toDateString()),
        );

        $resolved = [];
        foreach ($goals as $goal) {
            $current = $this->currentValue($ctx, $goal->metric);

            $resolved[] = [
                'id' => $goal->id,
                'title' => $goal->title,
                'current' => min($current, $goal->target),
                'target' => $goal->target,
                'unit' => $goal->unit,
                'is_completed' => $current >= $goal->target,
            ];
        }

        return $resolved;
    }

    public function currentValue(SeasonGamificationContext $ctx, string $metric): int|float
    {
        return match ($metric) {
            'season_sessions_completed' => $ctx->sessionsCompleted,
            'season_quality_completed' => $ctx->qualityCompleted,
            'season_longest_long_run_km' => $ctx->longestLongRunKm,
            'season_rest_honored' => $ctx->restHonored,
            self::RACE_GOAL_METRIC => $ctx->raceGoalMet ? 1 : 0,
            'season_ctl_growth' => $ctx->ctlGrowth,
            'season_consistent_weeks' => $ctx->consistentWeeks,
            'season_peak_weekly_km' => $ctx->peakWeeklyKm,
            default => throw new InvalidArgumentException("Unknown season goal metric: {$metric}"),
        };
    }
}

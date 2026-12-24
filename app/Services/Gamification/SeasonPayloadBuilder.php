<?php

declare(strict_types=1);

namespace App\Services\Gamification;

use App\Models\Season;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Builds the season read model for the Plan tab from the {@see Season} that
 * {@see \App\Services\Run\Plan\PlanPageAssembler} ensured.
 */
final readonly class SeasonPayloadBuilder
{
    public function __construct(
        private SeasonGoalResolver $goals,
    ) {
    }

    /**
     * @return array{starts_at: string, ends_at: string, week_index: int, total_weeks: int, goals: list<array{id: int, title: string, current: int|float, target: int|float, unit: string, is_completed: bool}>}|null
     */
    public function seasonPayload(User $user, ?Season $season, Carbon $today): ?array
    {
        if (!$season instanceof Season) {
            return null;
        }

        $firstMonday = $season->starts_at->copy()->startOfWeek(Carbon::MONDAY);
        $totalWeeks = max(1, (int) $firstMonday->diffInWeeks($season->ends_at->copy()->startOfWeek(Carbon::MONDAY)) + 1);
        $weekIndex = max(1, min($totalWeeks, (int) $firstMonday->diffInWeeks($today->copy()->startOfWeek(Carbon::MONDAY)) + 1));

        return [
            'starts_at' => $season->starts_at->toDateString(),
            'ends_at' => $season->ends_at->toDateString(),
            'week_index' => $weekIndex,
            'total_weeks' => $totalWeeks,
            'goals' => $this->goals->forSeason($user, $season, today: $today),
        ];
    }
}

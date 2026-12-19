<?php

declare(strict_types=1);

use App\Models\SeasonGoal;
use App\Services\Gamification\SeasonGamificationContext;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/** Unfreezes each open season's peak-week goal not yet reached, so the next regeneration sizes it from the biggest week before race week. */
return new class () extends Migration {
    public function up(): void
    {
        SeasonGoal::query()
            ->with('season')
            ->where('metric', SeasonService::PEAK_WEEKLY_KM_METRIC)
            ->whereNotNull('target_frozen_at')
            ->whereHas('season', static fn (Builder $season): Builder => $season->where('ends_at', '>=', Carbon::today()->toDateString()))
            ->eachById(static function (SeasonGoal $goal): void {
                if (SeasonGamificationContext::peakWeeklyKm($goal->season->user_id, $goal->season) < $goal->target) {
                    $goal->update(['target_frozen_at' => null]);
                }
            });
    }

    public function down(): void
    {
    }
};

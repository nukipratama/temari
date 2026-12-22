<?php

declare(strict_types=1);

use App\Enums\RaceChangeKind;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\RaceGoalChange;
use App\Models\RecommendationRevision;
use App\Services\Run\Plan\ComplianceScorer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/**
 * Settles the race days that past postponements left behind. A race older than its own history has
 * no earlier entry naming the day it left, so there it is any race day no race of the athlete was still set for.
 * A race postponed on its own day had that day rebuilt as another session, which counts as left too.
 */
return new class () extends Migration {
    public function up(): void
    {
        $scorer = app(ComplianceScorer::class);

        RaceGoal::query()
            ->whereHas('changes', static fn (Builder $query): Builder => $query->where('kind', RaceChangeKind::Postponed))
            ->with(['changes', 'user'])
            ->eachById(function (RaceGoal $race) use ($scorer): void {
                $leftDate = null;
                foreach ($race->changes as $change) {
                    if ($change->kind === RaceChangeKind::Postponed) {
                        foreach ($this->raceDaysLeftBy($change, $leftDate) as $row) {
                            $scorer->settleMovedRace($race->user, $row, Carbon::today());
                        }
                    }
                    $leftDate = $change->race_date;
                }
            });
    }

    public function down(): void
    {
    }

    /** @return Collection<int, PlannedSession> */
    private function raceDaysLeftBy(RaceGoalChange $postponement, ?Carbon $leftDate): Collection
    {
        $movedOn = $postponement->created_at->toDateString();

        return PlannedSession::query()
            ->where('user_id', $postponement->user_id)
            ->where('date', '<=', $movedOn)
            ->where(static fn (Builder $query): Builder => $query
                ->where('session_type', SessionType::Race)
                ->orWhere(static fn (Builder $query): Builder => $query
                    ->where('date', $movedOn)
                    ->where('pinned', false)
                    ->when(! $leftDate instanceof Carbon, static fn (Builder $query): Builder => $query->whereExists(
                        RecommendationRevision::query()
                            ->where('user_id', $postponement->user_id)
                            ->where('date', $movedOn)
                            ->where('original->session_type', SessionType::Race->value),
                    ))))
            ->when(
                $leftDate instanceof Carbon,
                static fn (Builder $query): Builder => $query->where('date', $leftDate?->toDateString()),
                static fn (Builder $query): Builder => $query->whereNotIn('date', RaceGoal::query()
                    ->select('race_date')
                    ->where('user_id', $postponement->user_id)
                    ->where(static fn (Builder $held): Builder => $held->whereNull('completed_at')->orWhereColumn('completed_at', '>=', 'race_date'))),
            )
            ->get();
    }
};

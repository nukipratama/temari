<?php

declare(strict_types=1);

use App\Enums\RaceChangeKind;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\RaceGoalChange;
use App\Services\Run\Plan\ComplianceScorer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/**
 * Settles the race days that past postponements left behind. A race older than its own history has
 * no earlier entry naming the day it left, so there it is any race day no race of the athlete holds.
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
        return PlannedSession::query()
            ->where('user_id', $postponement->user_id)
            ->where('session_type', SessionType::Race)
            ->where('date', '<=', $postponement->created_at->toDateString())
            ->when(
                $leftDate instanceof Carbon,
                static fn (Builder $query): Builder => $query->where('date', $leftDate?->toDateString()),
                static fn (Builder $query): Builder => $query->whereNotIn('date', RaceGoal::query()->select('race_date')->where('user_id', $postponement->user_id)),
            )
            ->get();
    }
};

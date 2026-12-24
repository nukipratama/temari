<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PlanRegenerationReason;
use App\Http\Requests\StoreRaceGoalRequest;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\RiegelProjector;
use App\Services\Run\Plan\PlanRegenerationService;
use App\Services\Run\Plan\RaceGoalService;
use App\Services\Run\Plan\RacePresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Race", not "Goal": the user-facing name for training-toward-a-race. The
 * DB layer still says `RaceGoal`/`race_goals` (implementation detail).
 */
class RaceController extends Controller
{
    private const int PAST_RACES_SHOWN = 5;

    public function index(Request $request, RiegelProjector $projector, RacePresenter $presenter, RaceGoalService $races): Response
    {
        /** @var User $user */
        $user = $request->user();

        $race = RaceGoal::query()->where('user_id', $user->id)->active()->first();
        $pastRaces = fn (): array => $this->pastRaces($user, $presenter);

        return Inertia::render('Race', [
            'has_race' => $race !== null,
            'closed_race' => $race === null ? $races->reopenable($user)?->only(['distance_m', 'goal_time_sec', 'name']) : null,
            'race' => Inertia::defer(fn (): ?array => $race === null ? null : $presenter->present($user, $race)),
            'projection' => Inertia::defer(fn (): ?array => $race === null ? null : $projector->project($user, (float) $race->distance_m)),
            'pacing' => Inertia::defer(fn (): ?array => $race === null ? null : $presenter->pacing($race)),
            'longest_run' => Inertia::defer(fn (): ?array => $race === null ? null : $presenter->longestRun($user, $race)),
            'later_race' => Inertia::defer(fn (): ?array => $race === null ? null : $presenter->laterRace($user, $race), 'later-race'),
            // With no race ahead the page opens on the last result, so it can't arrive late.
            'past_races' => $race === null ? $pastRaces : Inertia::defer($pastRaces),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pastRaces(User $user, RacePresenter $presenter): array
    {
        $races = RaceGoal::query()
            ->where('user_id', $user->id)
            ->whereNotNull('outcome')
            ->whereNotNull('completed_at')
            ->where('race_date', '<=', Carbon::today()->toDateString())
            ->orderByDesc('race_date')
            ->orderByDesc('id')
            ->limit(self::PAST_RACES_SHOWN)
            ->get();

        return array_values($races->map(static fn (RaceGoal $past): array => $presenter->presentPast($past))->all());
    }

    /**
     * With a race already active, or one that just closed, the request carries
     * an explicit intent: `update` (the default) revises that event and keeps
     * its season, `new` starts a new event and so a new season. See
     * {@see RaceGoalService}.
     */
    public function store(
        StoreRaceGoalRequest $request,
        RaceGoalService $races,
        PlanRegenerationService $regeneration,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();

        $race = $races->submit($user, $request->raceAttributes(), $request->intent());

        if (! $race->wasRecentlyCreated && ! $race->wasChanged(['race_date', 'goal_time_sec'])) {
            return back()->with('success', 'Your race is saved.');
        }

        // A date or target change reshapes the arc, so the plan is rebuilt now
        // rather than on Monday, and only when one of them actually moved.
        if (! $regeneration->regenerateForRequest($user, PlanRegenerationReason::Settings)) {
            return back()->with('info', 'Your race is saved. The plan update is queued.');
        }

        return back()->with('success', 'Your race is set. Temari will keep the plan honest against it.');
    }

    /**
     * Calls the race off and returns the plan to its self-scaled arc. The
     * event stays on record as cancelled, never deleted.
     */
    public function destroy(
        Request $request,
        RaceGoalService $races,
        PlanRegenerationService $regeneration,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();

        if (!$races->cancel($user) instanceof RaceGoal) {
            return back();
        }

        if (! $regeneration->regenerateForRequest($user, PlanRegenerationReason::Settings)) {
            return back()->with('info', 'Race cleared. The plan update is queued.');
        }

        return back()->with('success', 'Race cleared. Temari\'s back to building around your own running.');
    }
}

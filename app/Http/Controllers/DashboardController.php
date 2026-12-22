<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Enums\TimeTrialOutcome;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\StoryLine;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\RestDayEasePace;
use App\Services\Run\Plan\CurrentWeekPlanBuilder;
use App\Services\Run\Plan\WeekSizeExplainer;
use App\Services\Run\Story\BriefingComposer;
use App\Services\Run\Story\BriefingResult;
use App\Services\Run\Story\PastYouTrendBuilder;
use App\Services\Run\Story\Temari;
use App\Services\Run\Story\Vibe;
use App\Services\Weather\TodayRunForecast;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        Vibe $vibe,
        Temari $temari,
        BriefingComposer $briefingComposer,
        PastYouTrendBuilder $pastYouTrend,
        CurrentWeekPlanBuilder $weekPlanBuilder,
        ResolveTrailingWeeksAction $trailingWeeks,
        RestDayEasePace $restDayEasePace,
        WeekSizeExplainer $weekSize,
        TodayRunForecast $runForecast,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $today = Carbon::today();

        // Writes today's greeting row on first visit of the day. Kept in the
        // method body, not behind a prop closure: nothing on this page renders
        // it, so a closure would silently stop persisting it.
        $this->resolveGreeting($user, $temari, $vibe->current($user, $today), $today);

        // Lazy, not deferred: a closure only skips work on a partial reload
        // that doesn't name it (Inertia's `useAnalysisTrigger` poll), and still
        // runs on first paint.
        $props = [
            'briefing' => fn (): BriefingResult => $briefingComposer->compose($user, $today),
            'snapshot' => function () use ($user, $today, $trailingWeeks): ?WeeklySnapshot {
                $weekEnding = $today->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();

                return $trailingWeeks($user->id, $weekEnding, 1)
                    ->first(fn (WeeklySnapshot $row): bool => $row->week_ending->toDateString() === $weekEnding)
                    ?->makeHidden(['created_at', 'updated_at']);
            },
            'hasRuns' => fn (): bool => ActivityDetail::query()->forUser($user->id)->exists(),
            'pastYouTrend' => fn (): array => $pastYouTrend->payload($user, $today),
            'weekPlan' => fn (): ?array => $weekPlanBuilder->forUser($user, $today),
            'weekSize' => function () use ($user, $today, $weekSize): ?array {
                $change = $weekSize->changeFor($user, $today);

                return $change === null ? null : ['line' => $change['line'], 'facts' => $change['facts']];
            },
            'weatherLine' => fn (): ?array => $runForecast->lineFor($user),
            'intervalsIcu' => function () use ($user, $today): ?string {
                $connection = $user->intervalsIcuConnection;

                return $connection?->isBroken() === true ? 'broken' : $connection?->statusOn($today)?->value;
            },
            'pendingRaceOutcome' => function () use ($user, $today): ?array {
                $race = RaceGoal::query()
                    ->where('user_id', $user->id)
                    ->where('outcome', RaceOutcome::Pending)
                    ->where('race_date', '<', $today->toDateString())
                    ->orderByDesc('race_date')
                    ->first();

                return $race === null ? null : ['id' => $race->id, 'name' => $race->name, 'race_date' => $race->race_date->toDateString()];
            },
            'pendingTimeTrial' => function () use ($user): ?array {
                $trial = PlannedSession::query()
                    ->where('user_id', $user->id)
                    ->where('time_trial_outcome', TimeTrialOutcome::Asked)
                    ->orderByDesc('date')
                    ->first();

                return $trial === null ? null : ['id' => $trial->id, 'date' => $trial->date->toDateString(), 'distance_m' => (int) ($trial->prescription_race_context['distance_m'] ?? 0)];
            },
        ];

        // Only a planned rest day pays for this: every other day skips both
        // the query and the deferred round-trip.
        $todaySessionType = PlannedSession::query()
            ->where('user_id', $user->id)
            ->where('date', $today->toDateString())
            ->first()
            ?->session_type;
        if ($todaySessionType === SessionType::Rest) {
            $props['restDayEasePace'] = Inertia::defer(fn (): ?array => $restDayEasePace->forUser($user, $today));
        }

        return Inertia::render('Home', $props);
    }

    private function resolveGreeting(User $user, Temari $temari, string $vibeState, Carbon $today): StoryLine
    {
        $existing = StoryLine::query()
            ->where('user_id', $user->id)
            ->where('kind', StoryLine::KIND_DAILY_GREETING)
            ->where('for_date', $today->toDateString())
            ->first();

        return $existing ?? $temari->dailyGreeting($user, $vibeState, $today);
    }
}

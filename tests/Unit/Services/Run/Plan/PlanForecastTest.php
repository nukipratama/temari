<?php

declare(strict_types=1);

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolveSeasonAction;
use App\Enums\ExperienceLevel;
use App\Enums\IntentVerdict;
use App\Enums\PlannedSessionStatus;
use App\Enums\RaceChangeKind;
use App\Enums\RaceIntent;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PerformanceEvidence;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\RaceGoalChange;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\ComplianceScorer;
use App\Services\Run\Plan\EffectiveSession;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanForecast;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\RaceGoalService;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TrainingBaseline;
use App\Support\Numeric;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

const FORECAST_RETURNING_WEEKS = [20.0, 20.0, 20.0, 20.0, 20.0, 20.0, 20.0, 20.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 6.0, 7.0, 8.0, 8.5, 9.0, 8.0];

function forecastRun(User $user, Carbon $day, float $km, int $seconds): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => $seconds,
        'elapsed_time' => $seconds,
        'start_date_local' => $day->copy()->setTime(7, 0),
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => 0],
    ]);
}

function forecastSnapshot(User $user, Carbon $sunday, float $km, int $runs): void
{
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $sunday->toDateString(), 'distance_km' => $km, 'runs' => $km > 0.0 ? $runs : 0, 'form_status' => 'optimal']);
}

/** @param  list<float>  $weeksKm  each past week's distance, oldest first */
function forecastAthlete(array $weeksKm, int $sessions, ?int $raceM, ?string $raceDate, int $fiveKSec = 1_500): User
{
    $user = User::factory()->create();
    foreach (array_reverse($weeksKm) as $i => $km) {
        $sunday = Carbon::today()->subDay()->subWeeks($i);
        forecastSnapshot($user, $sunday, $km, $sessions);
        if ($km > 0.0) {
            forecastRun($user, $sunday, round($km * 0.4, 1), (int) ($km * 0.4 * 420));
        }
    }
    seedConfirmedEffort($user, 5_000, $fiveKSec, Carbon::today()->subWeek());
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Experienced, 'sessions_per_week' => $sessions]);
    if ($raceM !== null) {
        RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => $raceM, 'goal_time_sec' => (int) round($fiveKSec * ($raceM / 5_000) ** 1.06)]);
    }

    return $user;
}

/** @return array<string, float> Y-m-d => what the plan asks of each day of the week, sized as of `$asOf` */
function forecastAskedKm(User $user, Carbon $monday, Carbon $asOf): array
{
    app()->forgetScopedInstances();
    $rows = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', [$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()])->orderBy('date')->get();
    $baseline = app(TrainingBaseline::class)->forUser($user, $asOf);

    return PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);
}

/** Runs the days of a week in a date range at `$share` of what each asks for, grading each as its run lands. */
function forecastRunDays(User $user, Carbon $from, Carbon $to, float $share = 1.0): void
{
    $monday = $from->copy()->startOfWeek(Carbon::MONDAY);
    for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
        Carbon::setTestNow($day->copy()->setTime(8, 0));
        $row = PlannedSession::query()->where('user_id', $user->id)->where('date', $day->toDateString())->firstOrFail();
        $km = round(EffectiveSession::of($row, forecastAskedKm($user, $monday, $day)[$day->toDateString()])->coreKm * $share, 2);
        if ($km > 0.0 && ! $row->isExcused()) {
            forecastRun($user, $day, $km, TimeTrial::of($row)->aimTimeSec ?? (int) ($km * 420));
        }
        app(ComplianceScorer::class)->creditIfEarned($user, $day, $day);
        if (($row->prescribed_hard_minutes ?? 0) > 0) {
            $row->refresh()->update(['intent_verdict' => IntentVerdict::Hit, 'intent_evidence' => ['quality_progression' => 'eligible']]);
        }
    }
}

function forecastCloseWeek(User $user, Carbon $monday): void
{
    $ranKm = (float) ActivityDetail::query()->forUser($user->id)->whereBetween('start_date_local', [$monday->copy()->startOfDay(), $monday->copy()->addDays(6)->endOfDay()])->sum('distance') / 1000;
    forecastSnapshot($user, $monday->copy()->addDays(6), $ranKm, 3);
    Carbon::setTestNow($monday->copy()->addWeek()->setTime(8, 0));
    app()->forgetScopedInstances();
    $unsettled = PlannedSession::query()->where('user_id', $user->id)->where('status', PlannedSessionStatus::Planned)->where('date', '<', Carbon::today()->toDateString())->orderBy('date')->get();
    $verdicts = app(ComplianceScorer::class)->verdictsFor($user, $unsettled, Carbon::today());
    foreach ($unsettled as $row) {
        ComplianceScorer::applyVerdict($row, $verdicts[$row->date->toDateString()]);
    }
    app()->forgetScopedInstances();
}

/**
 * The forecast as the Plan page reads it, after settling the season.
 *
 * @return array<string, float>
 */
function forecastFor(User $user): array
{
    app()->forgetScopedInstances();

    return app(PlanForecast::class)->following($user, app(SeasonService::class)->ensureCurrent($user, Carbon::today()), Carbon::today())['km_by_week'] ?? [];
}

/**
 * Plans each remaining week on its Monday, runs it as written and returns what each Monday asked for.
 *
 * @return array<string, float>
 */
function forecastFollowed(User $user, int $weeks): array
{
    $asked = [];
    for ($i = 0; $i < $weeks; $i++) {
        $monday = Carbon::today();
        app()->forgetScopedInstances();
        app(Periodizer::class)->regenerate($user, $monday);
        $asked[$monday->toDateString()] = round(array_sum(forecastAskedKm($user, $monday, $monday)), 1);
        forecastRunDays($user, $monday, $monday->copy()->addDays(6));
        forecastCloseWeek($user, $monday);
    }

    return $asked;
}

/**
 * @param  array<string, float>  $asked
 * @param  array<string, float>  $forecast
 */
function expectForecastHeld(array $asked, array $forecast): void
{
    expect(array_keys($forecast))->toBe(array_keys($asked));
    foreach ($asked as $monday => $km) {
        expect($forecast[$monday])->toEqualWithDelta($km, 0.1001, "week of {$monday}");
    }
}

it('matches what the engine later asks of an athlete who follows the plan, week by week through the block', function (array $weeksKm, int $sessions, ?int $raceM, ?string $raceDate, int $fiveKSec, int $weeks): void {
    $user = forecastAthlete(array_values(array_map(Numeric::float(...), $weeksKm)), $sessions, $raceM, $raceDate, $fiveKSec);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, $weeks);

    expectForecastHeld(array_slice($asked, 1), $forecast);
})->with([
    'low-volume 10K back from a break' => [FORECAST_RETURNING_WEEKS, 3, 10_000, '2026-12-13', 1_917, 12],
    'low-volume 10K on the thirty-minute floor' => [array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917, 12],
    'steady four-run 10K' => [array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13', 1_500, 12],
    'half' => [array_fill(0, 20, 32.0), 4, 21_097, '2027-01-03', 1_500, 15],
    'marathon' => [array_fill(0, 20, 45.0), 5, 42_195, '2027-01-17', 1_400, 17],
]);

it('runs a low-volume half runner\'s trial at 5K until the single-run cap of its week holds a 10K, as forecast through the 10K', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 15.0), 3, 21_097, '2026-12-13', 1_850);
    PerformanceEvidence::query()->where('user_id', $user->id)->update(['performed_on' => '2026-07-27']);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 12);

    $trials = PlannedSession::query()->where('user_id', $user->id)->orderBy('date')->get()
        ->filter(static fn (PlannedSession $session): bool => TimeTrial::isTrial($session->prescription_race_context))
        ->map(static function (PlannedSession $trial) use ($user): array {
            $monday = $trial->date->copy()->startOfWeek(Carbon::MONDAY);
            $longestM = Numeric::float(ActivityDetail::query()->forUser($user->id)->where('start_date_local', '>=', $monday->copy()->subDays(TrainingBaseline::RECENT_RUN_WINDOW_DAYS))->where('start_date_local', '<', $monday)->max('distance'));

            return [(int) ($trial->prescription_race_context['distance_m'] ?? 0), TrainingBaseline::progressionCapKm($longestM / 1000) >= 10.0];
        })->values()->all();

    expect($trials)->toBe([[5_000, false], [10_000, true]]);
    // The weeks after the 10K drift by up to 0.3 km whether or not the trial waits for the cap.
    expectForecastHeld(array_slice($asked, 1, 7), array_slice($forecast, 0, 7));
});

it('matches through a season with no race, up to its last week', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, null, null, 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 12);

    expect($forecast)->toHaveCount(12);
    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 11));
});

it('shows the level rising for an athlete who had been running more than asked', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    foreach (range(1, 2) as $week) {
        $monday = Carbon::today();
        app(Periodizer::class)->regenerate($user, $monday);
        forecastRunDays($user, $monday, $monday->copy()->addDays(6), 1.1);
        forecastCloseWeek($user, $monday);
    }
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $openingKm = Season::query()->where('user_id', $user->id)->sole()->levelKm();
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 10);

    expect(Season::query()->where('user_id', $user->id)->sole()->levelKm())->toBeGreaterThan($openingKm);
    expectForecastHeld(array_slice($asked, 1), $forecast);
});

it('matches from the middle of a week with some of its days run', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917);
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    forecastRunDays($user, $monday, $monday->copy()->addDays(4));
    $forecast = forecastFor($user);
    forecastRunDays($user, $monday->copy()->addDays(5), $monday->copy()->addDays(6));
    forecastCloseWeek($user, $monday);

    expectForecastHeld(forecastFollowed($user, 11), $forecast);
});

it('keeps the days the athlete moved or skipped', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $next = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', ['2026-09-28', '2026-10-04'])->orderBy('date')->get();
    $easy = nonNull($next->first(fn (PlannedSession $row): bool => $row->session_type === SessionType::Easy));
    $rest = nonNull($next->first(fn (PlannedSession $row): bool => $row->session_type === SessionType::Rest));
    $easy->update(['session_type' => SessionType::Rest, 'pinned' => true]);
    $rest->update(['session_type' => SessionType::Easy, 'pinned' => true, 'skipped' => true]);
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 4);

    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 3));
});

it('holds the climb back after the race moved later', function (): void {
    $user = forecastAthlete([...array_fill(0, 16, 30.0), 18.0, 16.0, 14.0, 12.0], 4, 10_000, '2026-12-13');
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();
    RaceGoalChange::query()->create(['race_goal_id' => $race->id, 'user_id' => $user->id, 'kind' => RaceChangeKind::Postponed, 'race_date' => '2026-12-13', 'goal_time_sec' => $race->goal_time_sec]);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 6);

    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 5));
});

it('counts increases held for unscored load as released by next week', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $free = forecastFor($user);
    Season::query()->where('user_id', $user->id)->sole()->update(['increases_held' => true]);

    expect(array_slice(forecastFor($user), 1))->toBe(array_slice($free, 1));
});

it('writes nothing, reads little, and leaves the season as it stands', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $season = Season::query()->where('user_id', $user->id)->sole();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    app()->forgetScopedInstances();

    app(PlanForecast::class)->following($user, $season, Carbon::today());

    expect(array_filter($queries, fn (string $sql): bool => ! str_starts_with($sql, 'select')))->toBe([])
        ->and(count($queries))->toBeLessThanOrEqual(30)
        ->and($season->isDirty())->toBeFalse();
});

it('forecasts nothing before there is a plan', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, null, null);
    $season = Season::factory()->for($user)->create(['starts_at' => Carbon::today(), 'ends_at' => Carbon::today()->addWeeks(12)]);

    expect(app(PlanForecast::class)->following($user, $season, Carbon::today()))->toBeNull();
});

it('matches the easier week that follows a mostly missed one', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 26.0), 4, 10_000, '2026-12-13');
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    Carbon::setTestNow('2026-09-27 08:00:00');
    $forecast = forecastFor($user);
    forecastRunDays($user, Carbon::today(), Carbon::today());
    forecastCloseWeek($user, $monday);

    expectForecastHeld(forecastFollowed($user, 3), array_slice($forecast, 0, 3));
});

it('holds a comeback at its step after a week with a skipped long run', function (): void {
    $user = forecastAthlete([...array_fill(0, 14, 50.0), ...array_fill(0, 10, 12.0)], 3, null, null);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', ['2026-10-05', '2026-10-11'])->where('session_type', SessionType::Long)->sole()->update(['skipped' => true]);
    $forecast = forecastFor($user);

    $asked = forecastFollowed($user, 6);

    expectForecastHeld(array_slice($asked, 1), array_slice($forecast, 0, 5));
});

it('does not count a day already missed this week as run', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-12-13', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $followed = forecastFor($user);
    Carbon::setTestNow('2026-09-27 08:00:00');

    expect(Numeric::float(array_first(forecastFor($user))))->toBeLessThan(Numeric::float(array_first($followed)));
});

function forecastLongestKm(User $user, ?RaceGoal $movedRace = null): float
{
    app()->forgetScopedInstances();

    return nonNull(app(PlanForecast::class)->following($user, app(SeasonService::class)->ensureCurrent($user, Carbon::today()), Carbon::today(), $movedRace))['longest_run_km'];
}

function forecastLongestRunKm(User $user, string $raceDate): float
{
    return round(Numeric::float(ActivityDetail::query()->forUser($user->id)->whereBetween('start_date_local', [Carbon::parse('2026-08-22'), Carbon::parse($raceDate)])->max('distance')) / 1000, 1);
}

it('says how far the longest run gets before race day, time trials included', function (float $weekKm, int $sessions, int $raceM, string $raceDate, int $fiveKSec, int $weeks): void {
    $user = forecastAthlete(array_fill(0, 20, $weekKm), $sessions, $raceM, $raceDate, $fiveKSec);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $longestKm = forecastLongestKm($user);

    forecastFollowed($user, $weeks);

    expect($longestKm)->toEqualWithDelta(forecastLongestRunKm($user, $raceDate), 0.1001);
})->with([
    'low-volume 10K' => [10.0, 3, 10_000, '2026-11-15', 1_917, 8],
    'low-volume 15K with a time trial past its long run' => [10.0, 3, 15_000, '2026-11-15', 1_917, 8],
    'half' => [30.0, 4, 21_097, '2026-11-15', 1_500, 8],
]);

it('forecasts a race moved later the way the engine plans it once it is saved', function (int $raceM, int $weeksLater, string $today): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, $raceM, '2026-11-15', 1_917);
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    if (Carbon::parse($today)->gt($monday)) {
        forecastRunDays($user, $monday, Carbon::parse($today)->subDay());
    }
    Carbon::setTestNow(Carbon::parse($today)->setTime(8, 0));
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();
    $later = $race->race_date->copy()->addWeeks($weeksLater)->toDateString();
    $forecast = forecastLongestKm($user, (clone $race)->fill(['race_date' => $later]));

    app(RaceGoalService::class)->submit($user, ['race_date' => $later, 'distance_m' => $raceM, 'goal_time_sec' => $race->goal_time_sec], RaceIntent::Update);
    app()->forgetScopedInstances();
    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect($forecast)->toBe(forecastLongestKm($user));
})->with([
    '10K from a Monday' => [10_000, 4, '2026-09-21'],
    '10K from midweek' => [10_000, 6, '2026-09-24'],
    '15K' => [15_000, 5, '2026-09-21'],
    'half' => [21_097, 8, '2026-09-25'],
]);

it('writes nothing for a race moved later, and leaves the request\'s own reads as they were', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    app()->forgetScopedInstances();
    $season = app(ResolveSeasonAction::class)->latest($user->id);
    $race = app(ResolveActiveRaceAction::class)($user->id);
    $before = app(PlanForecast::class)->following($user, nonNull($season), Carbon::today());
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (! str_starts_with($query->sql, 'select')) {
            $writes[] = $query->sql;
        }
    });

    app(PlanForecast::class)->following($user, nonNull($season), Carbon::today(), (clone nonNull($race))->fill(['race_date' => '2026-12-20']));

    expect($writes)->toBe([])
        ->and(nonNull($season)->isDirty())->toBeFalse()
        ->and(app(ResolveActiveRaceAction::class)($user->id))->toBe($race)
        ->and(nonNull($race)->race_date->toDateString())->toBe('2026-11-15')
        ->and(app(TrainingBaseline::class)->forUser($user, Carbon::today()))->toEqual($baseline)
        ->and(app(PlanForecast::class)->following($user, nonNull($season), Carbon::today()))->toBe($before);
});

it('leaves the saved race as it stands when it forecasts a later one', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 10.0), 3, 10_000, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $before = forecastFor($user);
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();

    forecastLongestKm($user, (clone $race)->fill(['race_date' => '2026-12-20']));

    expect($race->refresh()->race_date->toDateString())->toBe('2026-11-15')
        ->and(forecastFor($user))->toBe($before);
});

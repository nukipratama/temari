<?php

declare(strict_types=1);

use App\Enums\IntentVerdict;
use App\Enums\NotificationKind;
use App\Enums\PlanPhase;
use App\Enums\PlannedSessionStatus;
use App\Enums\RaceIntent;
use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\InboxNotification;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\RecommendationView;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Gamification\SeasonGamificationContext;
use App\Services\Run\Metrics\TrainingLoad;
use App\Services\Run\Plan\ComplianceScorer;
use App\Services\Run\Plan\CurrentWeekKm;
use App\Services\Run\Plan\PlanInputsGatherer;
use App\Services\Run\Plan\PlanPageAssembler;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\RaceGoalService;
use App\Services\Run\Plan\RecommendationHistory;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\TimeTrial;
use App\Support\Numeric;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-10-05 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function postponementAthlete(): User
{
    $user = User::factory()->create();
    foreach (range(1, 6) as $weeksAgo) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($weeksAgo)->endOfWeek(Carbon::SUNDAY)->toDateString(),
            'runs' => 4,
            'distance_km' => 40.0,
        ]);
    }
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => Carbon::today()->subDays(2)->setTime(7, 0)->toDateTimeString(), 'distance' => 16_000]);
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 4]);

    return $user;
}

function currentWeekKm(User $user): float
{
    $current = nonNull(collect(app(PlanPageAssembler::class)->weeks($user, Carbon::today()))->firstWhere('type', 'current'));

    return Numeric::float(collect(arrayOf($current['days']))->sum(fn (mixed $day): float => Numeric::float(arrayOf($day)['distance_km'] ?? 0)));
}

it('keeps the season and asks for no catch-up when a race is postponed out of its taper', function (): void {
    $user = postponementAthlete();
    $races = app(RaceGoalService::class);
    $season = Season::factory()->for($user)->create([
        'starts_at' => '2026-06-08', 'ends_at' => '2026-10-10', 'anchor_weekly_volume_km' => 40.0, 'volume_floor_km' => 40.0,
    ]);
    $race = $races->submit($user, ['race_date' => '2026-10-10', 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    $season->update(['race_goal_id' => $race->id]);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    $taper = PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-10-05')->firstOrFail();
    $taperKm = currentWeekKm($user);

    $races->submit($user, ['race_date' => '2026-11-07', 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $resumed = PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-10-05')->firstOrFail();

    expect($taper->phase)->toBe(PlanPhase::Taper)
        ->and($resumed->phase)->not->toBe(PlanPhase::Taper)
        ->and(Season::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($season->refresh()->ends_at->toDateString())->toBe('2026-11-07')
        ->and(currentWeekKm($user))->toBeGreaterThan($taperKm)
        ->and(currentWeekKm($user))->toBeLessThanOrEqual(40.0 * 1.10);
});

/** @return array{float, float} */
function planTaperThenMoveRace(User $user, bool $viaRevision = true, string $newRaceDate = '2026-10-31'): array
{
    $races = app(RaceGoalService::class);
    $season = Season::factory()->for($user)->create([
        'starts_at' => '2026-06-08', 'ends_at' => '2026-11-07', 'anchor_weekly_volume_km' => 40.0, 'volume_floor_km' => 40.0,
    ]);
    $race = $races->submit($user, ['race_date' => '2026-10-10', 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    $season->update(['race_goal_id' => $race->id]);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $taperKm = currentWeekKm($user);

    if ($viaRevision) {
        $races->submit($user, ['race_date' => $newRaceDate, 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    } else {
        $race->update(['race_date' => $newRaceDate]);
    }
    app(Periodizer::class)->regenerate($user, Carbon::today());

    return [$taperKm, currentWeekKm($user)];
}

function weekKm(User $user, string $weekStart): float
{
    $week = nonNull(collect(app(PlanPageAssembler::class)->weeks($user, Carbon::today()))->firstWhere('week_start', $weekStart));

    return Numeric::float(collect(arrayOf($week['days']))->sum(fn (mixed $day): float => Numeric::float(arrayOf($day)['distance_km'] ?? 0)));
}

/**
 * The Mondays from the resumed week on whose plan holds no time trial.
 *
 * @return list<string>
 */
function weeksWithoutTrial(User $user): array
{
    $trialWeeks = PlannedSession::query()->where('user_id', $user->id)->get()
        ->filter(fn (PlannedSession $s): bool => TimeTrial::isTrial($s->prescription_race_context))
        ->map(fn (PlannedSession $s): string => $s->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString())->all();

    return array_values(array_diff(['2026-10-05', '2026-10-12', '2026-10-19'], $trialWeeks));
}

it('resumes a postponed taper no higher than 10% above the recent actual weeks', function (): void {
    $user = postponementAthlete();
    [$taperKm, $resumedKm] = planTaperThenMoveRace($user);

    expect($taperKm)->toBeLessThan(25.0)
        ->and($resumedKm)->toBeGreaterThan($taperKm)
        ->and($resumedKm)->toBeLessThanOrEqual(40.0 * 1.10);
});

it('ramps each later week by no more than 10% until the arc value is reached', function (): void {
    $user = postponementAthlete();
    planTaperThenMoveRace($user);

    $first = weekKm($user, '2026-10-05');
    $second = weekKm($user, '2026-10-12');

    expect(weeksWithoutTrial($user))->not->toContain('2026-10-05')
        ->and($first)->toBeLessThanOrEqual(40.0 * 1.10 + 0.1)
        ->and($second)->toBeGreaterThan($first)
        ->and($second)->toBeLessThanOrEqual(40.0 * 1.10 * 1.10 + 0.1);
});

it('keeps the ceiling for the week after a revision that resumes in a deload week', function (): void {
    $user = postponementAthlete();
    planTaperThenMoveRace($user, newRaceDate: '2026-11-07');

    $resumedPhase = PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-10-05')->value('phase');

    expect($resumedPhase)->toBe(PlanPhase::Deload)
        ->and(weekKm($user, '2026-10-12'))->toBeLessThanOrEqual(40.0 * 1.10 + 0.1);
});

it('leaves a plan regenerated without a recent revision as the arc says', function (): void {
    $user = postponementAthlete();
    planTaperThenMoveRace($user, viaRevision: false);

    expect(weeksWithoutTrial($user)[0])->toBe('2026-10-12')
        ->and(weekKm($user, '2026-10-12'))->toBeGreaterThan(40.0 * 1.10 * 1.10 + 0.1);
});

it('does not clamp a revision when there is too little recent history to bound it', function (): void {
    $user = postponementAthlete();
    WeeklySnapshot::query()->where('user_id', $user->id)->orderBy('week_ending')->limit(5)->delete();

    planTaperThenMoveRace($user);

    expect(weeksWithoutTrial($user)[0])->toBe('2026-10-12')
        ->and(weekKm($user, '2026-10-12'))->toBeGreaterThan(40.0 * 1.10 * 1.10 + 0.1);
});

function athleteThroughTaper(): User
{
    Carbon::setTestNow('2026-11-23 08:00:00');
    $user = postponementAthlete();
    $season = Season::factory()->for($user)->create([
        'starts_at' => '2026-08-24', 'ends_at' => '2026-12-06', 'anchor_weekly_volume_km' => 40.0, 'volume_floor_km' => 40.0,
    ]);
    $race = app(RaceGoalService::class)->submit($user, ['race_date' => '2026-12-06', 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    $season->update(['race_goal_id' => $race->id]);
    app(Periodizer::class)->regenerate($user, Carbon::today());

    Carbon::setTestNow('2026-11-30 08:00:00');
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-11-29', 'runs' => 4, 'distance_km' => 24.0]);
    app(Periodizer::class)->regenerate($user, Carbon::today());

    return $user;
}

function weekPhase(User $user, string $weekStart): PlanPhase
{
    return PlannedSession::query()->where('user_id', $user->id)->whereDate('date', $weekStart)->firstOrFail()->phase;
}

function postponeOnRaceDayTo(User $user, string $raceDate): void
{
    Carbon::setTestNow('2026-12-06 18:00:00');
    app(RaceGoalService::class)->submit($user, ['race_date' => $raceDate, 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    app(Periodizer::class)->regenerate($user, Carbon::today());

    Carbon::setTestNow('2026-12-07 08:00:00');
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-12-06', 'runs' => 3, 'distance_km' => 15.0]);
    app(Periodizer::class)->regenerate($user, Carbon::today());
}

it('rebuilds for a week at the pre-taper level before tapering again when a race is postponed two weeks past its taper', function (): void {
    $user = athleteThroughTaper();

    postponeOnRaceDayTo($user, '2026-12-20');

    expect(weekPhase($user, '2026-11-23'))->toBe(PlanPhase::Taper)
        ->and(weekPhase($user, '2026-11-30'))->toBe(PlanPhase::Taper)
        ->and(weekPhase($user, '2026-12-07'))->toBe(PlanPhase::Peak)
        ->and(weekPhase($user, '2026-12-14'))->toBe(PlanPhase::Taper)
        ->and(weekKm($user, '2026-12-07'))->toBeGreaterThan(40.0)
        ->and(weekKm($user, '2026-12-07'))->toBeLessThanOrEqual(40.0 * 1.10 + 0.1)
        ->and(weekKm($user, '2026-12-14'))->toBeLessThan(weekKm($user, '2026-12-07'));
});

it('keeps goal-pace work in the rebuild week after a short taper session was run too hard', function (): void {
    $user = athleteThroughTaper();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => '2026-11-14 07:00:00', 'distance' => 10_000, 'elapsed_time' => 3050, 'moving_time' => 3050, 'whole_run_record_sec' => 3050,
    ]);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-11-26')->firstOrFail()->update([
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Done,
        'intent_verdict' => IntentVerdict::TooHard,
        'intent_evidence' => ['advice_history' => 'shown', 'quality_progression' => 'eligible'],
        'prescribed_hard_minutes' => 8,
        'prescription_race_context' => ['kind' => '10k', 'distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'band' => 'on_track', 'rep_minutes' => 4],
    ]);

    postponeOnRaceDayTo($user, '2026-12-20');

    $goalPace = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', ['2026-12-07', '2026-12-13'])->get()
        ->first(static fn (PlannedSession $session): bool => ($session->prescription_race_context['kind'] ?? null) === '10k');

    expect($goalPace?->phase)->toBe(PlanPhase::Peak)
        ->and($goalPace?->prescribed_hard_minutes)->toBeGreaterThanOrEqual(8);
});

it('bounds the rebuild of a race postponed three weeks past its taper by the weeks before the taper', function (): void {
    $user = athleteThroughTaper();

    postponeOnRaceDayTo($user, '2026-12-27');

    expect(weekPhase($user, '2026-12-07'))->toBe(PlanPhase::Peak)
        ->and(weekPhase($user, '2026-12-14'))->toBe(PlanPhase::Taper)
        ->and(weekPhase($user, '2026-12-21'))->toBe(PlanPhase::Taper)
        ->and(weekKm($user, '2026-12-07'))->toBeGreaterThan(40.0)
        ->and(weekKm($user, '2026-12-07'))->toBeLessThanOrEqual(40.0 * 1.10 + 0.1);
});

it('keeps race week a taper week when a race is postponed one week past its taper', function (): void {
    $user = athleteThroughTaper();

    postponeOnRaceDayTo($user, '2026-12-13');

    expect(weekPhase($user, '2026-12-07'))->toBe(PlanPhase::Taper);
});

it('keeps a three-week taper when a race is postponed one week from inside its taper', function (): void {
    $user = athleteThroughTaper();

    app(RaceGoalService::class)->submit($user, ['race_date' => '2026-12-13', 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect(weekPhase($user, '2026-11-30'))->toBe(PlanPhase::Taper)
        ->and(weekPhase($user, '2026-12-07'))->toBe(PlanPhase::Taper);
});

it('rebuilds the same way, in the same season, when a race is postponed the day after race day', function (): void {
    $user = athleteThroughTaper();
    Carbon::setTestNow('2026-12-07 08:00:00');
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-12-06', 'runs' => 3, 'distance_km' => 15.0]);

    app(RaceGoalService::class)->submit($user, ['race_date' => '2026-12-20', 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect(Season::query()->where('user_id', $user->id)->pluck('ends_at')->map->toDateString()->all())->toBe(['2026-12-20'])
        ->and(weekPhase($user, '2026-12-07'))->toBe(PlanPhase::Peak)
        ->and(weekPhase($user, '2026-12-14'))->toBe(PlanPhase::Taper)
        ->and(weekKm($user, '2026-12-07'))->toBeGreaterThan(40.0);
});

function runOnRaceDay(User $user, int $distanceM, string $at = '2026-12-06 07:00:00'): ActivityDetail
{
    return ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => $at,
        'start_date_utc' => $at,
        'distance' => $distanceM,
    ]);
}

function showRaceAdvice(User $user): void
{
    $revision = app(RecommendationHistory::class)->record($user->id, '2026-12-06', ['session_type' => 'race'], [
        'session_type' => 'race', 'distance_km' => 10.0, 'segments' => [], 'paces' => null, 'skipped' => false, 'reason' => null,
    ]);
    RecommendationView::query()->create([
        'recommendation_revision_id' => $revision->id,
        'observation_id' => (string) Str::uuid(),
        'shown_at' => '2026-12-06 05:00:00',
    ]);
}

function raceDay(User $user): PlannedSession
{
    return PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-12-06')->firstOrFail();
}

function moveRaceTo(User $user, string $raceDate, RaceIntent $intent = RaceIntent::Update): void
{
    app(RaceGoalService::class)->submit($user, ['race_date' => $raceDate, 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], $intent);
    app(Periodizer::class)->regenerate($user, Carbon::today());
}

it('leaves an easy day graded done when a race is postponed on race day after a shorter run', function (): void {
    $user = athleteThroughTaper();
    showRaceAdvice($user);
    runOnRaceDay($user, 5_000);
    Carbon::setTestNow('2026-12-06 18:00:00');

    moveRaceTo($user, '2026-12-20');

    expect(raceDay($user)->only(['session_type', 'status', 'compliance_score', 'prescribed_km', 'race_distance_m', 'phase']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100, 'prescribed_km' => 5.0, 'race_distance_m' => null, 'phase' => PlanPhase::Taper]);

    Carbon::setTestNow('2026-12-07 08:00:00');
    $this->artisan('plan:score-compliance')->assertSuccessful();
    $this->artisan('plan:regrade-season')->assertSuccessful();

    expect(raceDay($user)->only(['session_type', 'status', 'compliance_score', 'prescribed_km']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100, 'prescribed_km' => 5.0]);
});

it('leaves a rest day when a race is postponed the day after with no run', function (): void {
    $user = athleteThroughTaper();
    Carbon::setTestNow('2026-12-07 08:00:00');
    $this->artisan('plan:score-compliance')->assertSuccessful();
    $graded = raceDay($user);

    moveRaceTo($user, '2026-12-20');

    expect($graded->status)->toBe(PlannedSessionStatus::Missed)
        ->and(raceDay($user)->only(['session_type', 'status', 'compliance_score', 'ran_anyway']))->toBe(['session_type' => SessionType::Rest, 'status' => PlannedSessionStatus::Done, 'compliance_score' => null, 'ran_anyway' => false]);
});

it('regrades a race day already graded partial when the race is postponed the day after', function (): void {
    $user = athleteThroughTaper();
    showRaceAdvice($user);
    runOnRaceDay($user, 5_000);
    Carbon::setTestNow('2026-12-07 08:00:00');
    $this->artisan('plan:score-compliance')->assertSuccessful();
    $graded = raceDay($user);

    moveRaceTo($user, '2026-12-20');

    expect($graded->status)->toBe(PlannedSessionStatus::Partial)
        ->and(raceDay($user)->only(['session_type', 'status', 'compliance_score']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100]);
});

it('keeps race day a rest day when a race is postponed that morning, until a run lands on it', function (): void {
    $user = athleteThroughTaper();
    Carbon::setTestNow('2026-12-06 08:00:00');

    moveRaceTo($user, '2026-12-20');
    $morning = raceDay($user);
    runOnRaceDay($user, 4_000, '2026-12-06 09:00:00');
    app(ComplianceScorer::class)->creditIfEarned($user, Carbon::today(), Carbon::today());
    $afterRun = raceDay($user);
    runOnRaceDay($user, 2_000, '2026-12-06 17:00:00');
    app(ComplianceScorer::class)->creditIfEarned($user, Carbon::today(), Carbon::today());
    $afterSecondRun = raceDay($user);
    ActivityDetail::query()->whereHas('activity', fn ($query) => $query->where('user_id', $user->id))->whereDate('start_date_local', '2026-12-06')->delete();
    app(ComplianceScorer::class)->regradeAfterDelete($user, Carbon::today(), Carbon::today());

    expect($morning->only(['session_type', 'status']))->toBe(['session_type' => SessionType::Rest, 'status' => PlannedSessionStatus::Planned])
        ->and($afterRun->only(['session_type', 'status', 'prescribed_km']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'prescribed_km' => 4.0])
        ->and($afterSecondRun->only(['session_type', 'status', 'prescribed_km']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'prescribed_km' => 6.0])
        ->and(raceDay($user)->only(['session_type', 'status']))->toBe(['session_type' => SessionType::Rest, 'status' => PlannedSessionStatus::Planned]);
});

it('leaves race day as it was when the race is replaced or cancelled rather than moved', function (bool $cancel): void {
    $user = athleteThroughTaper();
    runOnRaceDay($user, 5_000);
    Carbon::setTestNow('2026-12-07 08:00:00');
    $this->artisan('plan:score-compliance')->assertSuccessful();

    if ($cancel) {
        app(RaceGoalService::class)->cancel($user);
        app(Periodizer::class)->regenerate($user, Carbon::today());
    } else {
        moveRaceTo($user, '2026-12-20', RaceIntent::New);
    }

    expect(raceDay($user)->only(['session_type', 'race_distance_m', 'status', 'compliance_score']))->toBe(['session_type' => SessionType::Race, 'race_distance_m' => 10_000, 'status' => PlannedSessionStatus::Partial, 'compliance_score' => 50]);
})->with(['cancelled' => true, 'replaced' => false]);

it('leaves the rest of the week, its total and the pre-taper mean as they were', function (): void {
    $user = athleteThroughTaper();
    runOnRaceDay($user, 5_000);
    Carbon::setTestNow('2026-12-06 18:00:00');
    RaceGoal::query()->where('user_id', $user->id)->firstOrFail()->update(['race_date' => '2026-12-20']);
    $unsettled = nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()));

    app(ComplianceScorer::class)->settleMovedRace($user, raceDay($user), Carbon::today());
    $settled = nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()));
    Carbon::setTestNow('2026-12-07 08:00:00');
    $inputs = app(PlanInputsGatherer::class)->forUser($user, Carbon::today());

    expect($settled['km_by_date'])->toBe([...$unsettled['km_by_date'], '2026-12-06' => 5.0])
        ->and($settled['type_by_date']['2026-12-06'])->toBe(SessionType::Easy)
        ->and($settled['total_km'])->toBe(5.0)
        ->and($unsettled['total_km'])->toBe(5.0)
        ->and($inputs->taperWeeksRun)->toBe(2);
});

it('bounds the weeks after a moved race by the weeks before its taper', function (): void {
    $user = athleteThroughTaper();
    runOnRaceDay($user, 5_000);

    postponeOnRaceDayTo($user, '2026-12-20');

    expect(app(PlanInputsGatherer::class)->forUser($user, Carbon::today())->resumeTrailingMeanKm)->toBe(40.0);
});

it('stops counting a day its race moved away from toward the season\'s quality goal', function (): void {
    $user = athleteThroughTaper();
    runOnRaceDay($user, 5_000);
    Carbon::setTestNow('2026-12-07 08:00:00');
    $season = Season::query()->where('user_id', $user->id)->firstOrFail();
    $completed = fn (): int => SeasonGamificationContext::forSeason($user, $season, Carbon::today(), app(TrainingLoad::class))->qualityCompleted;
    $before = $completed();

    moveRaceTo($user, '2026-12-20');

    expect($before)->toBe(1)->and($completed())->toBe(0);
});

it('sizes an edited day as its new session, not by the run of the race that moved', function (): void {
    $user = athleteThroughTaper();
    Carbon::setTestNow('2026-12-06 08:00:00');
    moveRaceTo($user, '2026-12-20');
    $missed = PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-12-03')->firstOrFail();

    $this->actingAs($user)->patch(route('plan.sessions.update', $missed), ['date' => '2026-12-06'])->assertRedirect();

    expect($missed->session_type)->not->toBe(SessionType::Rest)
        ->and(raceDay($user)->only(['session_type', 'race_moved_ran_km']))->toBe(['session_type' => $missed->session_type, 'race_moved_ran_km' => null]);
});

it('keeps the rest day a race leaves while a rebuild that read the old race is about to write', function (): void {
    $user = athleteThroughTaper();
    Carbon::setTestNow('2026-12-06 08:00:00');
    $gathered = false;
    $moved = false;
    DB::listen(function (QueryExecuted $query) use (&$gathered): void {
        $gathered = $gathered || str_contains($query->sql, 'plan_adaptations');
    });
    Event::listen(function (TransactionBeginning $event) use (&$gathered, &$moved, $user): void {
        if ($gathered && ! $moved) {
            $moved = true;
            app(RaceGoalService::class)->submit($user, ['race_date' => '2026-12-20', 'distance_m' => 10_000, 'goal_time_sec' => 3000, 'name' => null], RaceIntent::Update);
        }
    });

    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect($moved)->toBeTrue()
        ->and(raceDay($user)->only(['session_type', 'race_moved_ran_km']))->toBe(['session_type' => SessionType::Rest, 'race_moved_ran_km' => 0.0]);
});

it('moves the same race in the same season when its new date comes after the nightly close and rebuild', function (string $enteredAt): void {
    $user = athleteThroughTaper();
    runOnRaceDay($user, 5_000);
    $race = RaceGoal::query()->where('user_id', $user->id)->firstOrFail();
    $season = Season::query()->where('user_id', $user->id)->firstOrFail();
    Carbon::setTestNow('2026-12-07 00:04:00');
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-12-06', 'runs' => 3, 'distance_km' => 15.0]);
    $this->artisan('plan:close-finished-races')->assertSuccessful();
    $this->artisan('plan:score-compliance')->assertSuccessful();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $afterClose = Season::query()->where('user_id', $user->id)->orderBy('starts_at')->pluck('race_goal_id')->all();
    $settled = $season->refresh()->record_settled_at;
    Carbon::setTestNow($enteredAt);

    moveRaceTo($user, '2026-12-20');

    expect($afterClose)->toBe([$race->id, null])
        ->and($settled)->not->toBeNull()
        ->and(RaceGoal::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$race->id])
        ->and($race->refresh()->completed_at)->toBeNull()
        ->and(Season::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$season->id])
        ->and($season->refresh()->only(['process_pct', 'performance_state', 'record_settled_at']))->toBe(['process_pct' => null, 'performance_state' => null, 'record_settled_at' => null])
        ->and($season->ends_at->toDateString())->toBe('2026-12-20')
        ->and(raceDay($user)->only(['session_type', 'status', 'prescribed_km']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'prescribed_km' => 5.0])
        ->and(weekPhase($user, '2026-12-14'))->toBe(PlanPhase::Taper)
        ->and(PlannedSession::query()->where('user_id', $user->id)->where('session_type', SessionType::Race)->pluck('date')->map->toDateString()->all())->toBe(['2026-12-20']);
})->with(['the morning after' => '2026-12-07 08:00:00', 'midweek' => '2026-12-09 19:00:00']);

it('carries on the season a race was trained in, not one a page load opened after race day', function (): void {
    $user = athleteThroughTaper();
    $season = Season::query()->where('user_id', $user->id)->firstOrFail();
    Carbon::setTestNow('2026-12-07 00:02:00');
    app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    Carbon::setTestNow('2026-12-07 00:04:00');
    $this->artisan('plan:close-finished-races')->assertSuccessful();
    app()->forgetScopedInstances();
    Carbon::setTestNow('2026-12-08 08:00:00');
    app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    $opened = Season::query()->where('user_id', $user->id)->orderBy('starts_at')->pluck('race_goal_id')->all();

    moveRaceTo($user, '2026-12-20');

    expect($opened)->toBe([$season->race_goal_id, $season->race_goal_id, null])
        ->and(Season::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$season->id])
        ->and($season->refresh()->ends_at->toDateString())->toBe('2026-12-20')
        ->and($season->record_settled_at)->toBeNull();
});

it('plans the week after a reopened race as it plans one moved on race day', function (): void {
    $onRaceDay = athleteThroughTaper();
    postponeOnRaceDayTo($onRaceDay, '2026-12-20');
    $week = static fn (User $user): array => PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', ['2026-12-07', '2026-12-20'])->orderBy('date')->get()
        ->map(static fn (PlannedSession $session): array => $session->only(['phase', 'session_type', 'volume_multiplier', 'prescribed_hard_minutes']))->all();

    $afterClose = athleteThroughTaper();
    Carbon::setTestNow('2026-12-07 00:04:00');
    WeeklySnapshot::factory()->for($afterClose)->create(['week_ending' => '2026-12-06', 'runs' => 3, 'distance_km' => 15.0]);
    $this->artisan('plan:close-finished-races')->assertSuccessful();
    app(Periodizer::class)->regenerate($afterClose, Carbon::today());
    Carbon::setTestNow('2026-12-07 08:00:00');
    moveRaceTo($afterClose, '2026-12-20');

    expect($week($afterClose))->toBe($week($onRaceDay));
});

it('starts a new race after one that was run, keeping its result to answer and its race day', function (int $distanceM): void {
    $user = athleteThroughTaper();
    runOnRaceDay($user, $distanceM);
    $race = RaceGoal::query()->where('user_id', $user->id)->firstOrFail();
    $season = Season::query()->where('user_id', $user->id)->firstOrFail();
    Carbon::setTestNow('2026-12-07 00:04:00');
    $this->artisan('plan:close-finished-races')->assertSuccessful();
    $this->artisan('plan:score-compliance')->assertSuccessful();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    Carbon::setTestNow('2026-12-07 08:00:00');

    moveRaceTo($user, '2026-12-27');
    Carbon::setTestNow('2026-12-07 09:00:00');

    $this->artisan('race:ask-outcome')->expectsOutputToContain('Asked 1 users')->assertSuccessful();
    expect(RaceGoal::query()->where('user_id', $user->id)->active()->pluck('id')->all())->not->toContain($race->id)->toHaveCount(1)
        ->and($race->refresh()->outcome)->toBe(RaceOutcome::Pending)
        ->and($race->race_date->toDateString())->toBe('2026-12-06')
        ->and($season->refresh()->ends_at->toDateString())->toBe('2026-12-06')
        ->and(raceDay($user)->only(['session_type', 'race_moved_ran_km']))->toBe(['session_type' => SessionType::Race, 'race_moved_ran_km' => null]);
})->with(['the full distance' => 10_000, 'the short end of the tolerance' => 9_000]);

it('leaves an easy day and the race on its new date when a race-length run syncs after the move', function (): void {
    $user = athleteThroughTaper();
    $race = RaceGoal::query()->where('user_id', $user->id)->firstOrFail();
    Carbon::setTestNow('2026-12-07 00:04:00');
    $this->artisan('plan:close-finished-races')->assertSuccessful();
    Carbon::setTestNow('2026-12-07 08:00:00');
    moveRaceTo($user, '2026-12-20');

    runOnRaceDay($user, 10_000);
    app(ComplianceScorer::class)->creditIfEarned($user, Carbon::parse('2026-12-06'), Carbon::today());

    expect(raceDay($user)->only(['session_type', 'status', 'prescribed_km']))->toBe(['session_type' => SessionType::Easy, 'status' => PlannedSessionStatus::Done, 'prescribed_km' => 10.0])
        ->and($race->refresh()->only(['completed_at', 'outcome']))->toBe(['completed_at' => null, 'outcome' => RaceOutcome::Pending])
        ->and($race->race_date->toDateString())->toBe('2026-12-20');
});

it('asks how a reopened race went again only after its new date', function (): void {
    $user = athleteThroughTaper();
    Carbon::setTestNow('2026-12-07 00:04:00');
    $this->artisan('plan:close-finished-races')->assertSuccessful();
    Carbon::setTestNow('2026-12-07 09:00:00');
    $this->artisan('race:ask-outcome')->expectsOutputToContain('Asked 1 users')->assertSuccessful();
    $unreadBefore = InboxNotification::unreadCountFor($user->id);

    Carbon::setTestNow('2026-12-07 12:00:00');
    moveRaceTo($user, '2026-12-20');
    $unreadAfter = InboxNotification::query()->where('user_id', $user->id)->where('kind', NotificationKind::RaceOutcome)->unread()->count();
    Carbon::setTestNow('2026-12-08 09:00:00');
    $this->artisan('race:ask-outcome')->expectsOutputToContain('Asked 0 users')->assertSuccessful();
    Carbon::setTestNow('2026-12-21 00:04:00');
    $this->artisan('plan:close-finished-races')->assertSuccessful();
    Carbon::setTestNow('2026-12-21 09:00:00');
    $this->artisan('race:ask-outcome')->expectsOutputToContain('Asked 1 users')->assertSuccessful();

    expect($unreadBefore)->toBeGreaterThan(0)
        ->and($unreadAfter)->toBe(0)
        ->and(InboxNotification::query()->where('user_id', $user->id)->where('kind', NotificationKind::RaceOutcome)->unread()->count())->toBe(1);
});

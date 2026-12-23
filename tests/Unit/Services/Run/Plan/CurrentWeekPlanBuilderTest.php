<?php

declare(strict_types=1);

use App\Enums\AdaptationReason;
use App\Enums\IngestState;
use App\Enums\PlanOverrideKind;
use App\Enums\PlanPhase;
use App\Enums\PlannedSessionStatus;
use App\Enums\PrescriptionReason;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\CurrentWeekPlanBuilder;
use App\Services\Run\Plan\PlanPageAssembler;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\RecommendationHistory;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\TrainingBaseline;
use App\Support\Numeric;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

// Every day Easy, so each week shares its easy volume evenly across seven
// days (see SegmentGenerator::coreKmFor()).
function seedWeekOfSessions(User $user, Carbon $weekStart, PlanPhase $phase = PlanPhase::Base): void
{
    for ($i = 0; $i < 7; $i++) {
        PlannedSession::factory()->for($user)->create([
            'date' => $weekStart->copy()->addDays($i),
            'phase' => $phase,
            'session_type' => SessionType::Easy,
        ]);
    }
}

/**
 * @param  array<string, mixed>  $day
 * @return array<mixed>
 */
function weekPlanShownReadiness(array $day): array
{
    $token = $day['recommendation_token'];
    $payload = Crypt::decryptString(is_string($token) ? $token : throw new InvalidArgumentException('Day recommendation_token is not a string.'));

    return arrayOf(data_get(json_decode($payload, true, flags: JSON_THROW_ON_ERROR), 'effective.readiness_assessment'));
}

/** @return array{sessions_this_week: int, phase: string, planned_km_this_week: float, planned_km_eased_from: float|null, credited_this_week: int, extra_this_week: int, hard_budget: array{cap_minutes: int, spent_minutes: int, booked_minutes: int, left_minutes: int}|null, hard_bookings: list<array{date: string, minutes: int}>, missed_yesterday: string|null, race_today: array{name: string|null, distance_km: float, goal_time_sec: int|null}|null, days: array<int, array<string, mixed>>} */
function weekPlanHome(User $user): array
{
    return nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
}

/**
 * @param  array<int, array<string, mixed>>  $days
 * @return array<string, mixed>
 */
function weekPlanDay(array $days, string $date): array
{
    return nonNull(collect($days)->firstWhere('date', $date));
}

/** @return list<array<mixed>> */
function weekPlanPlanDays(PlanPageAssembler $assembler, User $user): array
{
    $week = nonNull(collect($assembler->weeks($user, Carbon::today()))->firstWhere('type', 'current'));

    return array_values(array_map(arrayOf(...), arrayOf($week['days'])));
}

/**
 * @param  array<array<mixed>>  $days
 * @return array<array<mixed>>
 */
function weekPlanDaysByDate(array $days): array
{
    return array_column($days, null, 'date');
}

it('returns null when the current week has no planned sessions', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();

    $result = app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today());

    expect($result)->toBeNull();
    Carbon::setTestNow();
});

it('builds sessions_this_week, phase, and one day payload per planned session', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    seedWeekOfSessions($user, $weekStart);

    $result = weekPlanHome($user);

    expect($result['phase'])->toBe('base')
        ->and($result['days'])->toHaveCount(7)
        ->and($result['days'][0]['date'])->toBe($weekStart->toDateString());

    Carbon::setTestNow();
});

it('carries a recommendation token on today alone and ships no readiness assessment', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));

    $days = collect(weekPlanHome($user)['days']);
    $others = $days->reject(fn (array $day): bool => $day['date'] === Carbon::today()->toDateString());

    expect(weekPlanDay($days->all(), Carbon::today()->toDateString())['recommendation_token'])->not->toBe('')->toBeString()
        ->and($others)->toHaveCount(6)
        ->and($others->contains(fn (array $day): bool => array_key_exists('recommendation_token', $day)))->toBeFalse()
        ->and($days->contains(fn (array $day): bool => array_key_exists('readiness_assessment', $day)))->toBeFalse();

    Carbon::setTestNow();
});

it('shares the current week surplus projection between Home and Plan without writing it', function (): void {
    Carbon::setTestNow('2026-08-13 08:00:00');
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);

    foreach ([
        [0, SessionType::Easy, false],
        [1, SessionType::Rest, false],
        [2, SessionType::Rest, false],
        [3, SessionType::Rest, false],
        [4, SessionType::Easy, true],
        [5, SessionType::Easy, false],
        [6, SessionType::Long, false],
    ] as [$offset, $type, $pinned]) {
        PlannedSession::factory()->for($user)->create([
            'date' => $weekStart->copy()->addDays($offset),
            'phase' => PlanPhase::Base,
            'session_type' => $type,
            'pinned' => $pinned,
            'volume_multiplier' => 1.0,
        ]);
    }

    $assembler = app(PlanPageAssembler::class);
    $monday = nonNull(collect(weekPlanPlanDays($assembler, $user))->firstWhere('date', $weekStart->toDateString()));
    $mondayAskedKm = Numeric::float($monday['asked_km']);
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $weekStart->copy()->setTime(6, 0),
        'distance' => ($mondayAskedKm + 10.0) * 1000,
    ]);

    $planDays = weekPlanDaysByDate(weekPlanPlanDays($assembler, $user));
    $home = weekPlanHome($user);
    $homeDays = weekPlanDaysByDate($home['days']);
    $saturday = $weekStart->copy()->addDays(5)->toDateString();
    $friday = $weekStart->copy()->addDays(4)->toDateString();
    $sunday = $weekStart->copy()->addDays(6)->toDateString();
    $futureSaturday = PlannedSession::query()->where('user_id', $user->id)->whereDate('date', $saturday)->firstOrFail();
    $homeTotal = round(array_sum(array_column($home['days'], 'distance_km')), 1);
    $planTotal = round(array_sum(array_column($planDays, 'distance_km')), 1);
    $mondayDate = $weekStart->toDateString();

    expect($homeDays[$saturday]['session_type'])->toBe($planDays[$saturday]['session_type'])
        ->and($homeDays[$saturday]['distance_km'])->toBe($planDays[$saturday]['distance_km'])
        ->and($homeDays[$saturday]['segments'])->toEqual($planDays[$saturday]['segments'])
        ->and(nonNull($planDays[$saturday]['distance_km']))->toBeLessThan(Numeric::float(nonNull($planDays[$saturday]['asked_km'])))
        ->and($homeDays[$friday]['distance_km'])->toBe($homeDays[$friday]['asked_km'])
        ->and($homeDays[$sunday]['distance_km'])->toBe($homeDays[$sunday]['asked_km'])
        ->and($homeDays[$mondayDate]['credited_km'])->toBe(round($mondayAskedKm + 10.0, 1))
        ->and($home['planned_km_this_week'])->toBe(round($homeTotal - Numeric::float($homeDays[$mondayDate]['distance_km']) + Numeric::float($homeDays[$mondayDate]['credited_km']), 1))
        ->and($planTotal)->toBe($homeTotal)
        ->and($homeDays[$saturday]['eased_from'])->toBeNull()
        ->and($planDays[$saturday]['eased_from'])->toBeNull()
        ->and($futureSaturday->clamped_km)->toBeNull();

    Carbon::setTestNow();
});

it('does not add missed or readiness-reduced volume to future easy runs', function (?float $clampedKm): void {
    Carbon::setTestNow('2026-08-13 08:00:00');
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);

    foreach ([
        [0, SessionType::Easy, false],
        [1, SessionType::Rest, false],
        [2, SessionType::Rest, false],
        [3, SessionType::Rest, false],
        [4, SessionType::Easy, true],
        [5, SessionType::Easy, false],
        [6, SessionType::Long, false],
    ] as [$offset, $type, $pinned]) {
        PlannedSession::factory()->for($user)->create([
            'date' => $weekStart->copy()->addDays($offset),
            'phase' => PlanPhase::Deload,
            'session_type' => $type,
            'pinned' => $pinned,
            'volume_multiplier' => 1.0,
            'clamped_km' => $offset === 0 ? $clampedKm : null,
        ]);
    }

    $planDays = weekPlanDaysByDate(weekPlanPlanDays(app(PlanPageAssembler::class), $user));
    $home = weekPlanHome($user);
    $homeDays = weekPlanDaysByDate($home['days']);
    $saturday = $weekStart->copy()->addDays(5)->toDateString();

    expect($homeDays[$saturday]['distance_km'])->toBe($planDays[$saturday]['distance_km'])
        ->and($planDays[$saturday]['distance_km'])->toBe($planDays[$saturday]['asked_km'])
        ->and($planDays[$saturday]['eased_from'])->toBeNull()
        ->and(PlannedSession::query()->where('user_id', $user->id)->whereDate('date', $saturday)->value('clamped_km'))->toBeNull();

    Carbon::setTestNow();
})->with([
    'missed day' => [null],
    'readiness-reduced day' => [1.0],
]);

it('never prices an old race day at a newer race goal\'s time', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    seedWeekOfSessions($user, $weekStart);
    // A 10K race day left in this week by a goal that has since been retired,
    // and a fresh marathon goal a month out. The row keeps its own distance;
    // it must not borrow the new goal's four-hour finish, which over 10 km
    // would read as 24:00/km.
    PlannedSession::query()->where('user_id', $user->id)->where('date', $weekStart->copy()->addDay())->update([
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
    ]);
    RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-09-20',
        'distance_m' => 42_195,
        'goal_time_sec' => 14_400,
    ]);

    $result = weekPlanHome($user);

    $raceDay = weekPlanDay($result['days'], $weekStart->copy()->addDay()->toDateString());
    expect($raceDay['session_type'])->toBe('race')
        ->and($raceDay)->toHaveKey('segments.0.pace_sec_per_km')
        ->and(data_get($raceDay, 'segments.0.pace_sec_per_km'))->toBeNull()
        ->and($raceDay)->toHaveKey('pacing')
        ->and($raceDay['pacing'])->toBeNull();

    Carbon::setTestNow();
});

it('paces this week\'s race day over the goal time at the race\'s own position, on Home as on Plan', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    seedWeekOfSessions($user, $weekStart, PlanPhase::Taper);
    $raceDate = $weekStart->copy()->addDays(5)->toDateString();
    PlannedSession::query()->where('user_id', $user->id)->where('date', $raceDate)->update([
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
    ]);
    RaceGoal::factory()->for($user)->create([
        'race_date' => $raceDate,
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
        'pacing_position' => 4,
    ]);

    $homeDay = weekPlanDay(weekPlanHome($user)['days'], $raceDate);
    $planDay = weekPlanDaysByDate(weekPlanPlanDays(app(PlanPageAssembler::class), $user))[$raceDate];

    expect(data_get($homeDay, 'pacing.position'))->toBe(4)
        ->and(array_sum(array_column(arrayOf(data_get($homeDay, 'pacing.splits')), 'time_sec')))->toBe(3_000)
        ->and(data_get($homeDay, 'segments.0.pace_sec_per_km'))->toBe(300)
        ->and($planDay['pacing'])->toBe($homeDay['pacing']);

    Carbon::setTestNow();
});

it('scopes to the given user only', function (): void {
    Carbon::setTestNow('2026-08-12');
    $user = User::factory()->create();
    $other = User::factory()->create();
    seedWeekOfSessions($other, Carbon::today()->startOfWeek(Carbon::MONDAY));

    $result = app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today());

    expect($result)->toBeNull();
    Carbon::setTestNow();
});

it('credits a past day whose completed distance met the prescribed km', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    seedWeekOfSessions($user, $weekStart);

    // A stable anchor run, well outside this week, pins long_run_km so
    // Monday's own logged distance below can't retroactively change its own
    // target (TrainingBaseline reads the longest run in the trailing 28
    // days — logging Monday's own prescribed km would otherwise become that
    // longest run, shrinking the target it's being judged against).
    $anchorActivity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($anchorActivity)->create([
        'start_date_local' => $weekStart->copy()->subDays(20)->setTime(7, 0),
        'distance' => 20_000,
    ]);

    // Monday is one of the week's seven Easy days, sized at their even share
    // — see SegmentGenerator::coreKmFor(). Log exactly the prescribed km: unambiguously Done (100%), nowhere near
    // either the Partial floor or the Overreached ceiling.
    $baselineData = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $mondayTargetKm = SegmentGenerator::coreKmFor(
        SessionType::Easy,
        7,
        $baselineData['long_run_km'],
        1.0,
        $baselineData['long_run_cap_km'],
        easyFloorKm: $baselineData['easy_floor_km'],
    );
    $monday = $weekStart->copy();
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $monday->copy()->setTime(7, 0),
        'distance' => $mondayTargetKm * 1000,
    ]);

    $result = weekPlanHome($user);

    expect($result['credited_this_week'])->toBeGreaterThanOrEqual(1)
        ->and($result['days'][0]['status'])->toBe('done');

    Carbon::setTestNow();
});

it('renders ran_anyway true for a past, unscored rest day with a logged run', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    seedWeekOfSessions($user, $weekStart);

    $monday = $weekStart->copy();
    PlannedSession::query()->where('user_id', $user->id)->where('date', $monday->toDateString())->update([
        'session_type' => SessionType::Rest,
    ]);
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $monday->copy()->setTime(7, 0),
        'distance' => 5_000.0,
    ]);

    $result = weekPlanHome($user);
    $day = weekPlanDay($result['days'], $monday->toDateString());

    expect($day['status'])->toBe('done')
        ->and($day['ran_anyway'])->toBeTrue();

    Carbon::setTestNow();
});

it('applies the multi-week Build ramp, not an isolated week-1 multiplier', function (): void {
    Carbon::setTestNow('2026-08-24'); // a Monday, so "current week" starts exactly here
    $user = User::factory()->create();
    $currentWeekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);

    // A race goal, so the arc is not self-scaled — a self-scaled Build phase
    // holds flat at 1.0 by design and would never exercise the ramp this test
    // is about.
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-11-01', 'distance_m' => 10_000]);

    // 3 trailing Build weeks + the current (4th) Build week.
    for ($w = 3; $w >= 0; $w--) {
        seedWeekOfSessions($user, $currentWeekStart->copy()->subWeeks($w), PlanPhase::Build);
    }

    $result = weekPlanHome($user);

    // The 4th consecutive Build week (0-indexed k=3): BUILD_WEEKLY_RAMP ** 3.
    // A week computed in isolation (no trailing history) would wrongly see
    // k=0 and apply no ramp at all — this is exactly the drift the shared
    // PlanRenderer::weekPhasesAndMultipliers() computation exists to prevent.
    // All seven Easy days share the week evenly — see SegmentGenerator::coreKmFor().
    $baselineData = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $longRunKm = $baselineData['long_run_km'];
    $rampedMultiplier = 1.075 ** 3;
    $rampedTotalKm = round(SegmentGenerator::coreKmFor(SessionType::Easy, 7, $longRunKm, $rampedMultiplier, INF, easyFloorKm: $baselineData['easy_floor_km']) * 7, 1);
    $unrampedTotalKm = round(SegmentGenerator::coreKmFor(SessionType::Easy, 7, $longRunKm, 1.0, INF, easyFloorKm: $baselineData['easy_floor_km']) * 7, 1);

    expect($result['planned_km_this_week'])->toBe($rampedTotalKm)
        ->and($rampedTotalKm)->toBeGreaterThan($unrampedTotalKm); // strictly more than the un-ramped (k=0) total

    Carbon::setTestNow();
});

it('counts only training days, so a week off never credits itself', function (): void {
    Carbon::setTestNow('2026-08-16'); // the Sunday, so the whole week is past
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);

    // Two Easy days and five Rest days. Nothing is logged all week, so the
    // two training days score Missed and the five rest days score Done —
    // which must not make an entirely unrun week read as 5 credited.
    for ($i = 0; $i < 7; $i++) {
        PlannedSession::factory()->for($user)->create([
            'date' => $weekStart->copy()->addDays($i),
            'phase' => PlanPhase::Base,
            'session_type' => $i < 2 ? SessionType::Easy : SessionType::Rest,
        ]);
    }

    $result = weekPlanHome($user);

    expect($result['sessions_this_week'])->toBe(2)
        ->and($result['credited_this_week'])->toBe(0);

    Carbon::setTestNow();
});

it('counts each rest day run anyway as one extra, and a second run on a training day as none', function (): void {
    Carbon::setTestNow('2026-08-16'); // the Sunday, so the whole week is past
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);

    for ($i = 0; $i < 7; $i++) {
        PlannedSession::factory()->for($user)->create([
            'date' => $weekStart->copy()->addDays($i),
            'phase' => PlanPhase::Taper,
            'session_type' => in_array($i, [2, 3, 6], true) ? SessionType::Easy : SessionType::Rest,
        ]);
    }

    $runs = [[2, 6], [2, 7], [3, 15], [4, 14], [5, 9], [5, 18]];
    foreach ($runs as [$offset, $hour]) {
        $activity = Activity::factory()->for($user)->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => $weekStart->copy()->addDays($offset)->setTime($hour, 0),
            'distance' => 4_000.0,
        ]);
    }

    expect(weekPlanHome($user)['extra_this_week'])->toBe(2);

    Carbon::setTestNow();
});

it('sizes the ring by the days the week actually holds, not the weekly target', function (): void {
    Carbon::setTestNow('2026-08-16'); // Sunday
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);

    // A plan that began mid-week: WeekPlanBuilder never writes a row before
    // the day it ran, so only Saturday and Sunday exist. A denominator taken
    // from the baseline's weekly target would put the ring out of reach.
    foreach ([5, 6] as $offset) {
        PlannedSession::factory()->for($user)->create([
            'date' => $weekStart->copy()->addDays($offset),
            'phase' => PlanPhase::Base,
            'session_type' => SessionType::Easy,
        ]);
    }

    $result = weekPlanHome($user);

    expect($result['sessions_this_week'])->toBe(2);

    Carbon::setTestNow();
});

it('credits today once the run already clears the bar, without waiting for the nightly scorer', function (): void {
    Carbon::setTestNow('2026-08-12 19:00:00'); // a Wednesday evening
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    seedWeekOfSessions($user, $weekStart);

    $anchor = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($anchor)->create([
        'start_date_local' => $weekStart->copy()->subDays(20)->setTime(7, 0),
        'distance' => 20_000,
    ]);

    // Comfortably past the whole week's prescription, so today's own row
    // clears its target whatever the baseline resolves it to.
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::today()->copy()->setTime(17, 0),
        'distance' => 30_000,
    ]);

    $result = weekPlanHome($user);
    $today = weekPlanDay($result['days'], Carbon::today()->toDateString());

    expect($today['status'])->toBe('overreached')
        ->and($today['actual_km'])->toBe(30.0)
        ->and($today['activities'])->toHaveCount(1)
        ->and($result['credited_this_week'])->toBeGreaterThanOrEqual(1);

    Carbon::setTestNow();
});

it('reports the km it renders from today on, so a clamped today cannot disagree with the headline', function (): void {
    Carbon::setTestNow('2026-08-12');
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));

    $result = weekPlanHome($user);
    $fromToday = array_filter($result['days'], static fn (array $day): bool => $day['date'] >= Carbon::today()->toDateString());

    expect($result['planned_km_this_week'])
        ->toBe(round(array_sum(array_column($fromToday, 'distance_km')), 1));

    Carbon::setTestNow();
});

it('holds todays advisory clamp while a demanding run awaits hydration, then applies its evidence', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    [$row] = tempoToday($user);
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => Carbon::today()->endOfWeek(Carbon::SUNDAY)->toDateString(),
        'form_status' => 'overreaching',
        'monotony' => 1.0,
    ]);
    $activity = Activity::factory()->summaryOnly()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::today()->copy()->subDay()->setTime(12, 0),
        'elapsed_time' => 3600,
        'distance' => 10_000,
        'has_heartrate' => true,
        'trimp_edwards' => 130.0,
        'stream_summary' => ['time_in_zone_min' => ['Z2' => 20, 'Z4' => 12]],
    ]);

    $held = weekPlanDay(weekPlanHome($user)['days'], Carbon::today()->toDateString());

    $activity->update(['ingest_state' => IngestState::Detailed]);
    app()->forgetScopedInstances();

    $resumed = weekPlanDay(weekPlanHome($user)['days'], Carbon::today()->toDateString());

    expect($held['eased_from'])->toBeNull()
        ->and($resumed['session_type'])->toBe('easy')
        ->and(weekPlanShownReadiness($resumed)['reasons'])->toContain('demanding_session_within_24h');

    Carbon::setTestNow();
});

/** @return array{0: PlannedSession, 1: float} today's row turned into a tempo, and its stored core km */
function tempoToday(User $user): array
{
    $row = PlannedSession::query()->where('user_id', $user->id)->whereDate('date', Carbon::today())->firstOrFail();
    $row->update(['session_type' => SessionType::Tempo]);
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());

    return [$row, PlanRenderer::coreKmForSession($row, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'])];
}

/** A tempo day eased to easy at 00:01, distance held: today's card leads with the easy run, tempo as context. */
it('leads Home today with a tempo day eased to easy, tempo only as context', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    [$row, $storedKm] = tempoToday($user);
    $row->update(['clamped_km' => $storedKm]);

    $result = weekPlanHome($user);
    $today = weekPlanDay($result['days'], Carbon::today()->toDateString());

    expect($today['session_type'])->toBe('easy')
        ->and($today['distance_km'])->toBe($storedKm)
        ->and(data_get($today, 'eased_from.session_type'))->toBe('tempo')
        ->and($today)->toHaveKey('eased_from.distance_km')
        ->and(data_get($today, 'eased_from.distance_km'))->toBeNull()
        ->and($result['planned_km_eased_from'])->toBeNull();

    Carbon::setTestNow();
});

/** The week total counts today and later days at the km the plan shows, today's ease included; unrun past days credit nothing. */
it('takes todays recorded ease off the week total, with the un-eased total as eased-from', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    [$row, $storedKm] = tempoToday($user);
    $row->update(['clamped_km' => 1.0]);

    $result = weekPlanHome($user);
    $today = weekPlanDay($result['days'], Carbon::today()->toDateString());
    $fromToday = array_filter($result['days'], static fn (array $day): bool => $day['date'] >= Carbon::today()->toDateString());
    $total = round(array_sum(array_column($fromToday, 'distance_km')), 1);

    expect($today['distance_km'])->toBe(1.0)
        ->and($result['planned_km_this_week'])->toBe($total)
        ->and($result['planned_km_eased_from'])->toBe(round($total + $storedKm - 1.0, 1));

    Carbon::setTestNow();
});

/** Told 1 km, ran 1 km: the week card credits it rather than reading it short against the tempo. */
it('credits an eased today run to its eased distance, so a compliant week never reads short', function (): void {
    Carbon::setTestNow('2026-08-12 19:00:00');
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    [$row] = tempoToday($user);
    $row->update(['clamped_km' => 1.0]);
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::today()->setTime(17, 0),
        'distance' => 1000,
    ]);

    $result = weekPlanHome($user);
    $today = weekPlanDay($result['days'], Carbon::today()->toDateString());

    expect($today['status'])->toBe('done')
        ->and($today['distance_km'])->toBe(1.0);

    Carbon::setTestNow();
});

/**
 * A Saturday signup, backfill still landing: the first stored week holds Sat and
 * Sun alone, and the runs behind it sit earlier in the same calendar week. The
 * week card's own total covers those two rows and nothing else.
 */
it('totals the partial first week of a Saturday signup, not the runs behind it', function (): void {
    Carbon::setTestNow('2026-05-16 09:00:00');
    $user = User::factory()->create();

    foreach (['2026-05-16', '2026-05-17'] as $date) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'phase' => PlanPhase::Base,
            'session_type' => SessionType::Easy,
        ]);
    }
    seedWeekOfSessions($user, Carbon::parse('2026-05-18'));

    foreach (['2026-05-11', '2026-05-12', '2026-05-13'] as $date) {
        $activity = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => Carbon::parse($date.' 06:00:00'),
            'distance' => 10000,
        ]);
    }

    $result = weekPlanHome($user);

    expect(array_column($result['days'], 'date'))->toBe(['2026-05-16', '2026-05-17'])
        ->and($result['sessions_this_week'])->toBe(2)
        ->and($result['planned_km_this_week'])->toBe(round(array_sum(array_column($result['days'], 'distance_km')), 1));

    Carbon::setTestNow();
});

/**
 * A half-marathon season with a volume floor, Wednesday of a Build week: Monday
 * and Tuesday still unscored with their runs logged, and today either an easy
 * day or a tempo eased by yesterday's hard run, its clamp voice narrated.
 */
function weekPlanCharacterizationUser(bool $clampDay): User
{
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['distance_m' => 21_097, 'race_date' => '2026-10-18', 'goal_time_sec' => 6_900]);
    Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'anchor_weekly_volume_km' => 24.0,
        'volume_floor_km' => 27.0,
        'starts_at' => '2026-07-06',
        'ends_at' => '2026-10-18',
    ]);

    foreach ([0, 1, 2, 3, 4, 5, 6] as $weeksBack) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::parse('2026-08-16')->subWeeks($weeksBack)->toDateString(),
            'runs' => $weeksBack === 0 ? 3 : 4,
            'distance_km' => $weeksBack === 0 ? 17.5 : 22.0 + $weeksBack,
            'form_status' => $clampDay && $weeksBack === 0 ? 'overreaching' : 'optimal',
            'monotony' => 1.0,
        ]);
    }

    $layout = [SessionType::Easy, SessionType::Interval, SessionType::Easy, SessionType::Rest, SessionType::Easy, SessionType::Long, SessionType::Rest];
    foreach ([4, 3, 2, 1, 0] as $weeksBack) {
        $weekStart = Carbon::parse('2026-08-10')->subWeeks($weeksBack);
        foreach ($layout as $offset => $type) {
            $date = $weekStart->copy()->addDays($offset);
            PlannedSession::factory()->for($user)->create([
                'date' => $date,
                'phase' => $weeksBack === 1 ? PlanPhase::Deload : PlanPhase::Build,
                'session_type' => $weeksBack === 0 && $offset === 2 && $clampDay ? SessionType::Tempo : $type,
                'status' => $weeksBack === 0 ? PlannedSessionStatus::Planned : PlannedSessionStatus::Done,
            ]);
        }
    }

    foreach ([
        ['2026-08-08 07:00:00', 12_400.0, null],
        ['2026-08-10 06:00:00', 2_000.3, null],
        ['2026-08-10 12:30:00', 3_000.1, null],
        ['2026-08-10 18:00:00', 1_500.2, null],
        ['2026-08-11 12:00:00', 7_100.0, $clampDay ? ['time_in_zone_min' => ['Z2' => 20, 'Z4' => 12]] : null],
    ] as [$startedAt, $meters, $zones]) {
        ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed())->create([
            'start_date_local' => Carbon::parse($startedAt),
            'distance' => $meters,
            'moving_time' => (int) round($meters * 0.33),
            'elapsed_time' => (int) round($meters * 0.34),
            'trimp_edwards' => $zones === null ? 60.0 : 130.0,
            'stream_summary' => $zones,
        ]);
    }

    return $user;
}

/** @param  array<string, mixed>|null  $payload */
function weekPlanCharacterization(?array $payload): string
{
    $ids = [];
    $normalize = function (mixed $value, string $path = '') use (&$normalize, &$ids): mixed {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $child) {
            $childPath = $path.'.'.(is_int($key) ? '*' : $key);
            $value[$key] = match (true) {
                $key === 'recommendation_token' && is_string($child) => $normalize(json_decode(Crypt::decryptString($child), true, flags: JSON_THROW_ON_ERROR), $childPath),
                is_string($key) && is_int($child) && preg_match('/(^|_)id$/', $key) === 1 => $ids[$childPath][$child] ??= count($ids[$childPath] ?? []) + 1,
                default => $normalize($child, $childPath),
            };
        }

        return $value;
    };

    return json_encode($normalize($payload), JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
}

it('renders the week plan payload its fixture records', function (bool $clampDay, string $fixture): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = weekPlanCharacterizationUser($clampDay);
    $file = base_path("tests/fixtures/week-plan/{$fixture}.json");

    $cold = weekPlanCharacterization(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
    app()->forgetScopedInstances();
    $warm = weekPlanCharacterization(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));

    if (getenv('UPDATE_WEEK_PLAN_FIXTURES') === '1') {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, $cold);
    }

    expect($cold)->toBe(File::get($file))
        ->and($warm)->toBe($cold)
        ->and(str_contains($cold, 'easy today, replacing tempo because you had a demanding session within 24h.'))->toBe($clampDay);

    Carbon::setTestNow();
})->with([
    'normal day' => [false, 'normal-day'],
    'clamp day' => [true, 'clamp-day'],
]);

it('hands today the advice the plan page holds as current, so its view is never refused as stale', function (bool $clampDay): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = weekPlanCharacterizationUser($clampDay);
    $history = app(RecommendationHistory::class);

    $homeToken = weekPlanDay(weekPlanHome($user)['days'], '2026-08-12')['recommendation_token'];
    $current = app(PlanPageAssembler::class)->recommendationToken($user, Carbon::today(), '2026-08-12');

    expect(RecommendationHistory::sameAdvice($history->advice(is_string($homeToken) ? $homeToken : ''), $history->advice((string) $current)))->toBeTrue();

    Carbon::setTestNow();
})->with([
    'normal day' => [false],
    'clamp day' => [true],
]);

it('builds the readiness context once on a live clamp day', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = weekPlanCharacterizationUser(true);
    $lastWeekReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$lastWeekReads): void {
        $lastWeekReads += str_contains($query->sql, 'as total_distance') ? 1 : 0;
    });

    $today = weekPlanDay(weekPlanHome($user)['days'], '2026-08-12');

    expect(data_get($today, 'eased_from.voice'))->toBe('easy today, replacing tempo because you had a demanding session within 24h.')
        ->and($lastWeekReads)->toBe(1);

    Carbon::setTestNow();
});

it('reads a recorded ease with no stored assessment fresh while history is still loading', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    [$row] = tempoToday($user);
    $row->update(['clamped_km' => 5.0, 'readiness_assessment' => null]);
    ActivityDetail::factory()->for(Activity::factory()->summaryOnly()->for($user))->create([
        'start_date_local' => Carbon::today()->copy()->subDay()->setTime(12, 0),
        'elapsed_time' => 3600,
        'distance' => 10_000,
        'has_heartrate' => true,
        'trimp_edwards' => 130.0,
        'stream_summary' => ['time_in_zone_min' => ['Z2' => 20, 'Z4' => 12]],
    ]);
    $result = weekPlanHome($user);

    expect(data_get(weekPlanDay($result['days'], '2026-08-12'), 'eased_from.voice'))->toBe('easy today, replacing tempo because you had a demanding session within 24h.');

    Carbon::setTestNow();
});

it('reads the current week\'s planned sessions once on home', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = weekPlanCharacterizationUser(false);
    $sessionReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$sessionReads): void {
        $sessionReads += str_starts_with($query->sql, 'select * from `planned_sessions`') ? 1 : 0;
    });

    app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today());

    expect($sessionReads)->toBe(1);

    Carbon::setTestNow();
});

it('shows Home today\'s interval as written once the athlete overrides the readiness ease', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = User::factory()->create();
    seedDemandingRunYesterday($user);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-12', 'session_type' => SessionType::Interval]);
    $week = PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-08-10']);

    $offered = weekPlanDay(weekPlanHome($user)['days'], '2026-08-12');

    expect($offered['session_type'])->toBe('easy')
        ->and(data_get($offered, 'override.state'))->toBe('offered');

    $week->update(['override_kind' => PlanOverrideKind::ReadinessEase, 'override_date' => '2026-08-12', 'overridden_at' => Carbon::now('UTC')]);
    $taken = weekPlanDay(weekPlanHome($user)['days'], '2026-08-12');

    expect($taken['session_type'])->toBe('interval')
        ->and($taken['eased_from'])->toBeNull()
        ->and(data_get($taken, 'override.state'))->toBe('taken');
    Carbon::setTestNow();
});

it('offers Home the session a ran-too-hard week dropped, on the day the week as written holds it', function (): void {
    $user = User::factory()->create();
    seedRanTooHardWeek($user);
    app(Periodizer::class)->regenerate($user);

    $days = weekPlanHome($user)['days'];

    expect(data_get(weekPlanDay($days, '2026-09-17'), 'override'))->toBe([
        'kind' => 'weekly_drop',
        'state' => 'offered',
        'label' => "bring back thursday's interval",
        'reason' => AdaptationReason::RanTooHard->detail(100, 100, -1),
    ])
        ->and(array_filter(array_column($days, 'override')))->toHaveCount(1);
    Carbon::setTestNow();
});

it('locks the dropped session near the race, naming the window, and names what the day was once it has passed', function (): void {
    $user = User::factory()->create();
    seedRanTooHardWeek($user);
    app(Periodizer::class)->regenerate($user);
    RaceGoal::query()->where('user_id', $user->id)->update(['race_date' => '2026-10-04', 'distance_m' => 21_097]);
    app()->forgetScopedInstances();

    expect(data_get(weekPlanDay(weekPlanHome($user)['days'], '2026-09-17'), 'override'))->toMatchArray([
        'kind' => 'weekly_drop',
        'state' => 'locked',
        'blocker' => '2 weeks before race week',
    ])
        ->and(data_get(weekPlanDay(weekPlanHome($user)['days'], '2026-09-17'), 'dropped_from'))->toBe(['session_type' => 'interval', 'time_trial' => false]);

    Carbon::setTestNow('2026-09-18 08:00:00');
    RaceGoal::query()->where('user_id', $user->id)->update(['race_date' => '2026-10-11']);
    app()->forgetScopedInstances();
    app(Periodizer::class)->regenerate($user);
    $thursday = weekPlanDay(weekPlanHome($user)['days'], '2026-09-17');

    expect(data_get($thursday, 'dropped_from'))->toBe(['session_type' => 'interval', 'time_trial' => false])
        ->and(data_get($thursday, 'override'))->toBeNull();
    Carbon::setTestNow();
});

it('marks a day the hard-day count made easy, and keeps the mark once the day has passed', function (): void {
    Carbon::setTestNow('2026-09-18 08:00:00');
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-16', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Tempo, 'prescribed_hard_minutes' => 0, 'prescription_reason' => PrescriptionReason::HardDaysFull]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-17', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Easy, 'prescription_reason' => PrescriptionReason::HardDaySpacing]);

    $days = weekPlanHome($user)['days'];

    expect(data_get(weekPlanDay($days, '2026-09-16'), 'hard_day_why'))->toBe(PrescriptionReason::HardDaysFull->line())
        ->and(data_get(weekPlanDay($days, '2026-09-17'), 'hard_day_why'))->toBeNull();
    Carbon::setTestNow();
});

it('eases Home\'s today again under a taken readiness override once the ceiling drops below moderate', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00');
    $user = User::factory()->create();
    seedDemandingRunYesterday($user);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-12', 'session_type' => SessionType::Interval]);
    PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-08-10', 'override_kind' => PlanOverrideKind::ReadinessEase, 'override_date' => '2026-08-12', 'overridden_at' => Carbon::now('UTC')]);
    seedShortRunToday($user);

    $day = weekPlanDay(weekPlanHome($user)['days'], '2026-08-12');

    expect($day['session_type'])->toBe('easy')
        ->and(data_get($day, 'override.state'))->toBe('taken');
    Carbon::setTestNow();
});

it('carries the week\'s hard-minute wallet and what each day ahead has booked from it', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-08-16')->update(['prescribed_hard_minutes' => 15]);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-08-10')->update(['prescribed_hard_minutes' => 20]);
    PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-08-10', 'hard_cap_minutes' => 30]);

    $result = weekPlanHome($user);

    expect($result['hard_budget'])->toBe(['cap_minutes' => 30, 'spent_minutes' => 0, 'booked_minutes' => 15, 'left_minutes' => 15])
        ->and($result['hard_bookings'])->toBe([['date' => '2026-08-16', 'minutes' => 15]]);

    Carbon::setTestNow();
});

it("ships yesterday's session as movable only when it was missed", function (PlannedSessionStatus $status, ?string $expected): void {
    Carbon::setTestNow('2026-08-12 09:00:00'); // a Wednesday
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-08-14')->update(['session_type' => SessionType::Rest]);
    PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-08-11')->update(['status' => $status]);

    expect(weekPlanHome($user)['missed_yesterday'])->toBe($expected);

    Carbon::setTestNow();
})->with([
    'missed' => [PlannedSessionStatus::Missed, '2026-08-11'],
    'done' => [PlannedSessionStatus::Done, null],
]);

it('names the race and its goal on race day only', function (string $raceDate, int $distanceM, ?array $expected): void {
    Carbon::setTestNow('2026-08-12 09:00:00');
    $user = User::factory()->create();
    seedWeekOfSessions($user, Carbon::today()->startOfWeek(Carbon::MONDAY));
    RaceGoal::factory()->for($user)->create(['name' => 'City 10K', 'race_date' => $raceDate, 'distance_m' => $distanceM, 'goal_time_sec' => 3_375]);

    expect(weekPlanHome($user)['race_today'])->toBe($expected);

    Carbon::setTestNow();
})->with([
    'today' => ['2026-08-12', 10_000, ['name' => 'City 10K', 'distance_km' => 10.0, 'goal_time_sec' => 3_375]],
    'today, over a distance one decimal cannot hold' => ['2026-08-12', 1_609, ['name' => 'City 10K', 'distance_km' => 1.609, 'goal_time_sec' => 3_375]],
    'later this week' => ['2026-08-15', 10_000, null],
]);

<?php

declare(strict_types=1);

use App\Enums\PlannedSessionStatus;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\AI\Agent\Tools\PlanContextTool;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Plan\CurrentWeekKm;
use App\Services\Run\Plan\CurrentWeekPlanBuilder;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

const WEEK_KM_WEDNESDAY = '2026-10-07';

const WEEK_KM_TODAY = '2026-10-08';

const WEEK_KM_SATURDAY = '2026-10-10';

const WEEK_KM_SUNDAY = '2026-10-11';

beforeEach(fn () => Carbon::setTestNow(WEEK_KM_TODAY.' 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

/**
 * A week with a past pinned make-up easy day, today and Saturday easy, all
 * three asked at their even 3.3 km share, and a Sunday long run at 6.8. The
 * runs carry no moving time, so no easy pace floors the days.
 */
function issueWeek(?float $wednesdayRunKm): User
{
    $user = User::factory()->create();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => '2026-09-24 07:00:00',
        'distance' => 10_000,
        'moving_time' => null,
    ]);
    if ($wednesdayRunKm !== null) {
        ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
            'start_date_local' => WEEK_KM_WEDNESDAY.' 07:00:00',
            'distance' => $wednesdayRunKm * 1000,
            'moving_time' => null,
        ]);
    }
    $multiplier = 6.8 / app(TrainingBaseline::class)->forUser($user, Carbon::today())['long_run_km'];

    foreach ([
        '2026-10-05' => [SessionType::Rest, []],
        '2026-10-06' => [SessionType::Rest, []],
        WEEK_KM_WEDNESDAY => [SessionType::Easy, ['pinned' => true, 'prescribed_km' => 4.4, 'status' => $wednesdayRunKm === null ? PlannedSessionStatus::Missed : PlannedSessionStatus::Done]],
        WEEK_KM_TODAY => [SessionType::Easy, []],
        '2026-10-09' => [SessionType::Rest, []],
        WEEK_KM_SATURDAY => [SessionType::Easy, []],
        WEEK_KM_SUNDAY => [SessionType::Long, []],
    ] as $date => [$type, $attributes]) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'phase' => PlanPhase::Deload,
            'session_type' => $type,
            'volume_multiplier' => $multiplier,
            ...$attributes,
        ]);
    }

    return $user;
}

/** @return array<string, array<mixed>> */
function narratedWeek(User $user): array
{
    $tool = new PlanContextTool($user, Carbon::today(), Carbon::parse(WEEK_KM_SUNDAY), app(TrainingBaseline::class), app(VdotEstimator::class), app(TrainingPaceCalculator::class));

    $days = [];
    foreach (arrayOf($tool->handle([])['days']) as $day) {
        $day = arrayOf($day);
        $date = $day['date'];
        $days[is_string($date) ? $date : throw new InvalidArgumentException('Day date is not a string.')] = $day;
    }

    return $days;
}

it('totals the issue week at the km the plan asks for, and the page, header and narrator agree on Saturday', function (): void {
    $user = issueWeek(5.0);

    $week = nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()));
    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
    $days = array_column($home['days'], null, 'date');
    $targetKm = round(array_sum(array_column($home['days'], 'asked_km')), 1);

    expect([$days[WEEK_KM_WEDNESDAY]['asked_km'], $days[WEEK_KM_TODAY]['asked_km'], $days[WEEK_KM_SATURDAY]['asked_km'], $days[WEEK_KM_SUNDAY]['asked_km']])->toBe([3.3, 3.3, 3.3, 6.8])
        ->and($targetKm)->toBe(16.7)
        ->and($days[WEEK_KM_WEDNESDAY]['credited_km'])->toBe(5.0)
        ->and($week['scale_by_date'][WEEK_KM_SATURDAY])->toEqualWithDelta((16.7 - 5.0 - 6.8) / (3.3 + 3.3), 0.0001)
        ->and($week['scale_by_date'][WEEK_KM_TODAY])->toBe($week['scale_by_date'][WEEK_KM_SATURDAY])
        ->and($days[WEEK_KM_TODAY]['distance_km'])->toBe(2.4)
        ->and($days[WEEK_KM_SATURDAY]['distance_km'])->toBe(2.4)
        ->and($week['km_by_date'][WEEK_KM_SATURDAY])->toBe(2.4)
        ->and(narratedWeek($user)[WEEK_KM_SATURDAY]['distance_km'])->toBe(2.4)
        ->and(narratedWeek($user)[WEEK_KM_TODAY]['distance_km'])->toBe($days[WEEK_KM_TODAY]['distance_km'])
        ->and($home['planned_km_this_week'])->toBe(round(5.0 + 2.4 + 2.4 + 6.8, 1))
        ->and($home['planned_km_this_week'])->toEqualWithDelta($targetKm, 0.1)
        ->and($home['planned_km_eased_from'])->toBeNull();
});

it('drops the total by a missed day\'s km, since the cap never makes them up', function (): void {
    $user = issueWeek(null);

    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
    $days = array_column($home['days'], null, 'date');

    expect($days[WEEK_KM_SATURDAY]['distance_km'])->toBe(3.3)
        ->and(narratedWeek($user)[WEEK_KM_SATURDAY]['distance_km'])->toBe(3.3)
        ->and($home['planned_km_this_week'])->toBe(round(16.7 - 3.3, 1));
});

it('ends above the plan\'s target when the trim is floor-bound and cannot absorb an overrun', function (): void {
    $user = issueWeek(7.0);

    $week = nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()));
    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
    $days = array_column($home['days'], null, 'date');

    expect($week['scale_by_date'][WEEK_KM_SATURDAY])->toBe(0.7)
        ->and($week['scale_by_date'][WEEK_KM_TODAY])->toBe(0.7)
        ->and($days[WEEK_KM_SATURDAY]['distance_km'])->toBe(round(3.3 * 0.7, 1))
        ->and(narratedWeek($user)[WEEK_KM_SATURDAY]['distance_km'])->toBe(round(3.3 * 0.7, 1))
        ->and($home['planned_km_this_week'])->toBe(round(7.0 + 2 * round(3.3 * 0.7, 1) + 6.8, 1))
        ->and($home['planned_km_this_week'])->toBeGreaterThan(16.7);
});

it('gives the narrator today\'s advised session, its type and km together', function (): void {
    $user = issueWeek(5.0);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', WEEK_KM_TODAY)->update(['session_type' => SessionType::Tempo]);
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => WEEK_KM_SUNDAY,
        'form_status' => 'overreaching',
        'monotony' => 1.0,
    ]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => WEEK_KM_WEDNESDAY.' 12:00:00',
        'elapsed_time' => 3600,
        'distance' => 10_000,
        'has_heartrate' => true,
        'trimp_edwards' => 130.0,
        'stream_summary' => ['time_in_zone_min' => ['Z2' => 20, 'Z4' => 12]],
    ]);

    $today = nonNull(collect(nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()))['days'])->firstWhere('date', WEEK_KM_TODAY));
    $narrated = narratedWeek($user)[WEEK_KM_TODAY];

    expect(data_get($today, 'eased_from.session_type'))->toBe('tempo')
        ->and($today['session_type'])->toBe('easy')
        ->and([$narrated['session_type'], $narrated['distance_km']])->toBe([$today['session_type'], $today['distance_km']]);
});

it('gives the narrator a later easy-prescribed interval as the easy run the page shows', function (): void {
    $user = issueWeek(5.0);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-10-09')->update([
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 0,
    ]);

    $friday = nonNull(collect(nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()))['days'])->firstWhere('date', '2026-10-09'));
    $narrated = narratedWeek($user)['2026-10-09'];

    expect($friday['session_type'])->toBe('easy')
        ->and([$narrated['session_type'], $narrated['distance_km']])->toBe([$friday['session_type'], $friday['distance_km']]);
});

it('hands the week plan each run day\'s pace window from the athlete\'s VDOT', function (): void {
    $user = issueWeek(4.4);
    $this->partialMock(VdotEstimator::class)->shouldReceive('estimate')->andReturn(['vdot' => 45.0]);
    $calculator = app(TrainingPaceCalculator::class);
    $marathon = $calculator->fromVdot(45.0)['marathon'];
    $slowEnd = $calculator->easySlowEndSecPerKm(45.0);

    $week = nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()));
    $today = nonNull(collect(nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()))['days'])->firstWhere('date', WEEK_KM_TODAY));

    expect($week['easy_slow_end_sec_per_km'])->toBe($slowEnd)
        ->and(data_get($today, 'segments.0.pace_range'))->toBe(['fast_sec_per_km' => $marathon, 'slow_sec_per_km' => $slowEnd]);
});

it('trims an easy-quality today like an easy day, with no readiness advice to ease it', function (): void {
    $user = issueWeek(5.0);
    seedDemandingRunYesterday($user);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', WEEK_KM_TODAY)
        ->update(['session_type' => SessionType::Tempo, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null]);

    $week = nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()));
    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
    $today = array_column($home['days'], null, 'date')[WEEK_KM_TODAY];

    expect($week['clamp'])->toBeNull()
        ->and($today['advice_note'])->toBeNull()
        ->and($today['session_type'])->toBe('easy')
        ->and($week['scale_by_date'][WEEK_KM_TODAY])->toBe(0.7)
        ->and($today['asked_km'])->toBe(4.4)
        ->and($today['distance_km'])->toBe(3.1);
});

it('gives a race day the athlete has already run no step-down', function (): void {
    $user = issueWeek(5.0);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', WEEK_KM_TODAY)
        ->update(['session_type' => SessionType::Race, 'race_distance_m' => 10_000]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => WEEK_KM_TODAY.' 06:30:00',
        'distance' => 5_000,
    ]);

    expect(nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()))['clamp'])->toBeNull();
});

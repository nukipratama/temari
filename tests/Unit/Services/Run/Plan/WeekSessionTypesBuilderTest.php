<?php

declare(strict_types=1);

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Plan\CurrentWeekPlanBuilder;
use App\Services\Run\Plan\WeekSessionTypesBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function seedMixedWeek(User $user, Carbon $weekStart): void
{
    $types = [
        SessionType::Easy,
        SessionType::Rest,
        SessionType::Tempo,
        SessionType::Easy,
        SessionType::Rest,
        SessionType::Interval,
        SessionType::Long,
    ];

    foreach ($types as $offset => $type) {
        PlannedSession::factory()->for($user)->create([
            'date' => $weekStart->copy()->addDays($offset),
            'phase' => PlanPhase::Base,
            'session_type' => $type,
        ]);
    }
}

/** @return array{easy: int, marathon: int, threshold: int, interval: int}|null */
function pacesFor(User $user, Carbon $today): ?array
{
    return app(TrainingPaceCalculator::class)->fromVdotResult(
        app(VdotEstimator::class)->estimate($user, $today),
    );
}

it('returns nothing when the current week has no planned sessions', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();

    $result = app(WeekSessionTypesBuilder::class)->forUser($user, Carbon::today(), null, null);

    expect($result)->toBe([]);
    Carbon::setTestNow();
});

it('reports one training day per session, in weekday order, and drops the rest days', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $today = Carbon::today();
    seedMixedWeek($user, $today->copy()->startOfWeek(Carbon::MONDAY));

    $result = app(WeekSessionTypesBuilder::class)->forUser($user, $today, pacesFor($user, $today), null);

    expect(array_column($result, 'weekday'))->toBe(['mon', 'wed', 'thu', 'sat', 'sun'])
        ->and(array_column($result, 'session_type'))->toBe(['easy', 'tempo', 'easy', 'interval', 'long'])
        ->and($result[4]['distance_km'])->toBeGreaterThan($result[0]['distance_km']);

    Carbon::setTestNow();
});

it('sizes a day exactly as the week plan Home renders does', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $today = Carbon::today();
    seedMixedWeek($user, $today->copy()->startOfWeek(Carbon::MONDAY));

    $ladder = app(WeekSessionTypesBuilder::class)->forUser($user, $today, pacesFor($user, $today), null);
    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, $today));

    $homeKmByWeekday = [];
    foreach ($home['days'] as $day) {
        $homeKmByWeekday[strtolower(Carbon::parse(is_string($day['date']) ? $day['date'] : throw new InvalidArgumentException('Day date is not a string.'))->format('D'))] = $day['distance_km'];
    }

    $ladderKmByWeekday = [];
    foreach ($ladder as $day) {
        $ladderKmByWeekday[$day['weekday']] = $day['distance_km'];
    }

    expect($ladderKmByWeekday)->toBe(array_intersect_key($homeKmByWeekday, $ladderKmByWeekday));

    Carbon::setTestNow();
});

it('sizes a lengthened quality day as Home does', function (): void {
    Carbon::setTestNow('2026-08-12');
    $user = User::factory()->create();
    $today = Carbon::today();
    seedMixedWeek($user, $today->copy()->startOfWeek(Carbon::MONDAY));
    seedConfirmedEffort($user, 5_000, 1_917, $today->copy()->subWeek());
    $unlengthened = nonNull(collect(app(WeekSessionTypesBuilder::class)->forUser($user, $today, pacesFor($user, $today), null))->firstWhere('session_type', 'tempo'));
    PlannedSession::query()->where('user_id', $user->id)->where('session_type', SessionType::Tempo)->sole()
        ->update(['prescribed_hard_minutes' => 20, 'prescribed_pace_band' => PaceBand::Threshold, 'prescribed_pace_sec_per_km' => 390]);

    $ladder = nonNull(collect(app(WeekSessionTypesBuilder::class)->forUser($user, $today, pacesFor($user, $today), null))->firstWhere('session_type', 'tempo'));
    $home = nonNull(collect(nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, $today))['days'])->firstWhere('session_type', 'tempo'));

    expect($ladder['distance_km'])->toBe($home['distance_km'])
        ->and($ladder['distance_km'])->toBeGreaterThan($unlengthened['distance_km']);

    Carbon::setTestNow();
});

// The accent on Profile's pace ladder follows this flag rather than the
// viewer's own clock, so it has to answer to the date it is handed.
it('flags the day that is today, from the date it is given', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    seedMixedWeek($user, $weekStart);

    $wednesday = app(WeekSessionTypesBuilder::class)->forUser($user, Carbon::today(), null, null);
    $saturday = app(WeekSessionTypesBuilder::class)->forUser($user, $weekStart->copy()->addDays(5), null, null);

    expect(array_column($wednesday, 'is_today', 'weekday'))
        ->toBe(['mon' => false, 'wed' => true, 'thu' => false, 'sat' => false, 'sun' => false])
        ->and(array_column($saturday, 'is_today', 'weekday'))
        ->toBe(['mon' => false, 'wed' => false, 'thu' => false, 'sat' => true, 'sun' => false]);

    Carbon::setTestNow();
});

it('sizes a race day from the distance the row stores for itself', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today,
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
    ]);

    $result = app(WeekSessionTypesBuilder::class)->forUser($user, $today, pacesFor($user, $today), null);

    expect($result)->toHaveCount(1)
        ->and($result[0]['session_type'])->toBe('race')
        ->and($result[0]['distance_km'])->toBe(10.0);

    Carbon::setTestNow();
});

it('sizes a day as Home does while a marathon goal is active', function (): void {
    Carbon::setTestNow('2026-08-12'); // a Wednesday
    $user = User::factory()->create();
    $today = Carbon::today();
    seedMixedWeek($user, $today->copy()->startOfWeek(Carbon::MONDAY));
    // A marathon block shapes a long or tempo day differently, and the row
    // itself carries no distance to read that from — only the goal does.
    RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-11-01',
        'distance_m' => 42_195,
        'goal_time_sec' => 14_400,
    ]);

    $race = app(ResolveActiveRaceAction::class)($user->id);
    $ladder = app(WeekSessionTypesBuilder::class)->forUser($user, $today, pacesFor($user, $today), (float) nonNull($race)->distance_m);
    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, $today));

    $homeKmByWeekday = [];
    foreach ($home['days'] as $day) {
        $homeKmByWeekday[strtolower(Carbon::parse(is_string($day['date']) ? $day['date'] : throw new InvalidArgumentException('Day date is not a string.'))->format('D'))] = $day['distance_km'];
    }

    $ladderKmByWeekday = [];
    foreach ($ladder as $day) {
        $ladderKmByWeekday[$day['weekday']] = $day['distance_km'];
    }

    expect($ladderKmByWeekday)->toBe(array_intersect_key($homeKmByWeekday, $ladderKmByWeekday));

    Carbon::setTestNow();
});

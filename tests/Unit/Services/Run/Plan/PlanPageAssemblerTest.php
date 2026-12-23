<?php

declare(strict_types=1);

use App\Enums\AdaptationReason;
use App\Enums\IngestState;
use App\Enums\PlannedSessionStatus;
use App\Enums\PlanOverrideKind;
use App\Enums\PlanPhase;
use App\Enums\RaceOutcome;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlanAdaptation;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\ClampNarrationContext;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanPageAssembler;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\QualityOverride;
use App\Services\Run\Plan\ReadinessClamp;
use App\Services\Run\Metrics\ReadinessCeiling;
use App\Services\Run\Plan\RaceAmbitionAssessor;
use App\Services\Run\Plan\SessionEditRules;
use App\Services\Run\Plan\TrainingBaseline;
use App\Support\Numeric;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-10 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function planPageAssembler(): PlanPageAssembler
{
    return app(PlanPageAssembler::class);
}

function assemblerAthlete(): User
{
    $user = User::factory()->create();
    foreach (range(0, 3) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($i)->toDateString(),
            'runs' => 4,
            'distance_km' => 30.0,
        ]);
    }

    return $user;
}

/**
 * @param  array<mixed>  $day
 * @return array<mixed>
 */
function assemblerShownReadiness(array $day): array
{
    $token = $day['recommendation_token'];
    $payload = Crypt::decryptString(is_string($token) ? $token : throw new InvalidArgumentException('Day recommendation_token is not a string.'));

    return arrayOf(data_get(json_decode($payload, true, flags: JSON_THROW_ON_ERROR), 'effective.readiness_assessment'));
}

/**
 * @param  list<array<string, mixed>>  $weeks
 * @return Collection<int, array<mixed>>
 */
function assemblerPlannedDays(array $weeks): Collection
{
    return collect($weeks)->flatMap(fn (array $week): array => array_map(arrayOf(...), arrayOf($week['days'])))->values();
}

/** @return list<array<mixed>> */
function assemblerCurrentDays(PlanPageAssembler $assembler, User $user): array
{
    $week = nonNull(collect($assembler->weeks($user, Carbon::today()))->firstWhere('type', 'current'));

    return array_values(array_map(arrayOf(...), arrayOf($week['days'])));
}

it('returns no race payload when the athlete has no active goal', function (): void {
    expect(planPageAssembler()->race(assemblerAthlete()))->toBeNull();
});

it('names the active race and the day it is run', function (): void {
    $user = assemblerAthlete();
    RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-10-31',
        'distance_m' => 10_000,
        'name' => 'City 10K',
    ]);

    expect(planPageAssembler()->race($user))->toBe(['race_date' => '2026-10-31', 'name' => 'City 10K']);
});

it('ensures the season once even though three props ask for it', function (): void {
    $assembler = planPageAssembler();
    $user = assemblerAthlete();
    $today = Carbon::today();

    $assembler->season($user, $today);
    $assembler->seasonSummary($user, $today);
    $assembler->seasonAdherencePct($user, $today);

    expect(Season::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('carries the under-ready line on the first Plan visit of a short block, and not after', function (): void {
    $assembler = planPageAssembler();
    $user = assemblerAthlete();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-26', 'distance_m' => 10_000]);
    $today = Carbon::today();

    expect(nonNull($assembler->season($user, $today))['under_ready_line'])
        ->toBe("Twelve weeks is tighter than I'd pick for this one, so we build what we can and race what we've built.")
        ->and(nonNull($assembler->season($user, $today))['under_ready_line'])->toBeNull();
});

it('has nothing to explain about a week the adapter never touched', function (): void {
    expect(planPageAssembler()->adaptation(assemblerAthlete(), Carbon::today()))->toBeNull();
});

it('shows next week only while a hot easy day puts a session in it at stake', function (bool $drop): void {
    $user = assemblerAthlete();
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => '2026-08-10',
        'next_week_drop' => $drop ? ['date' => '2026-08-20', 'time_trial' => false, 'session_type' => 'tempo'] : null,
    ]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-10', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Easy]);
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::parse('2026-08-10 06:00:00'),
        'moving_time' => 3000,
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => 800],
    ]);

    $nextWeek = planPageAssembler()->nextWeek($user, Carbon::today());

    expect($nextWeek === null ? null : $nextWeek['drop']['date'])->toBe($drop ? '2026-08-20' : null);
})->with(['a session at stake' => [true], 'nothing next week to lose' => [false]]);

it('has no next week to show while no easy day ran hot', function (): void {
    expect(planPageAssembler()->nextWeek(assemblerAthlete(), Carbon::today()))->toBeNull();
});

it('explains the current week in the adapter\'s own words', function (): void {
    $user = assemblerAthlete();
    PlanAdaptation::query()->create([
        'user_id' => $user->id,
        'week_start' => Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString(),
        'reason' => AdaptationReason::MissedWeek,
        'deload' => true,
        'quality_delta' => -1,
        'adherence_pct' => 0,
    ]);

    expect(planPageAssembler()->adaptation($user, Carbon::today()))->toBe([
        'reason' => AdaptationReason::MissedWeek->value,
        'headline' => AdaptationReason::MissedWeek->headline(),
        'detail' => AdaptationReason::MissedWeek->detail(0),
        'deload' => true,
        'changed' => true,
    ]);
});

it('marks a week the plan left as written, unless something else moved it', function (array $overrides, bool $changed): void {
    $user = assemblerAthlete();
    PlanAdaptation::query()->create([
        'user_id' => $user->id,
        'week_start' => Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString(),
        'reason' => AdaptationReason::Steady,
        'deload' => false,
        'quality_delta' => 0,
        'adherence_pct' => 100,
        ...$overrides,
    ]);

    expect(nonNull(planPageAssembler()->adaptation($user, Carbon::today()))['changed'])->toBe($changed);
})->with([
    'on plan' => [[], false],
    'ahead of race pace' => [['reason' => AdaptationReason::AheadOfRacePace], false],
    'ran too hard' => [['reason' => AdaptationReason::RanTooHard], true],
    'under the volume floor' => [['volume_floor_km' => 20.0], true],
    'increases held' => [['increases_held' => true], true],
]);

it('says where the week\'s time trial went when the adaptation left it no slot', function (): void {
    $user = assemblerAthlete();
    $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
    PlanAdaptation::query()->create([
        'user_id' => $user->id,
        'week_start' => $weekStart->toDateString(),
        'reason' => AdaptationReason::RanTooHard,
        'deload' => false,
        'quality_delta' => -1,
        'adherence_pct' => 100,
        'deferred_time_trial' => ['distance_m' => 5_000, 'moved_to' => $weekStart->copy()->addWeeks(2)->toDateString()],
    ]);

    expect(nonNull(planPageAssembler()->adaptation($user, Carbon::today()))['detail'])
        ->toBe(AdaptationReason::RanTooHard->detail(100, 100, -1)." this week's 5k time trial waits 2 weeks.");
});

it('says so when the deload takes the week under the season\'s volume floor', function (): void {
    $user = assemblerAthlete();
    PlanAdaptation::query()->create([
        'user_id' => $user->id,
        'week_start' => Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString(),
        'reason' => AdaptationReason::LowReadiness,
        'deload' => true,
        'quality_delta' => 0,
        'adherence_pct' => 100,
        'volume_floor_km' => 25.91,
    ]);

    expect(nonNull(planPageAssembler()->adaptation($user, Carbon::today()))['detail'])
        ->toBe(AdaptationReason::LowReadiness->detail(100).' that puts it under your usual 25.9 km a week, on purpose.');
});

it('explains volume and stimulus adherence separately when key work misses', function (): void {
    $user = assemblerAthlete();
    PlanAdaptation::query()->create([
        'user_id' => $user->id,
        'week_start' => Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString(),
        'reason' => AdaptationReason::MissedStimulus,
        'deload' => false,
        'quality_delta' => 0,
        'adherence_pct' => 100,
        'stimulus_adherence_pct' => 50,
    ]);

    expect(nonNull(planPageAssembler()->adaptation($user, Carbon::today()))['detail'])
        ->toContain("you ran all of last week's distance, but only half of the latest settled key work landed")
        ->toContain('does not add another quality session');
});

it('says the build is waiting when the block holds its increases for unscored load', function (): void {
    $user = assemblerAthlete();
    PlanAdaptation::query()->create([
        'user_id' => $user->id,
        'week_start' => Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString(),
        'reason' => AdaptationReason::Steady,
        'deload' => false,
        'quality_delta' => 0,
        'adherence_pct' => 100,
        'increases_held' => true,
    ]);

    expect(nonNull(planPageAssembler()->adaptation($user, Carbon::today()))['detail'])
        ->toBe(AdaptationReason::Steady->detail(100).' the build and the longer long runs wait until your recent runs are scored.');
});

it('has no weeks to render before anything has been planned', function (): void {
    expect(planPageAssembler()->weeks(assemblerAthlete(), Carbon::today()))->toBe([]);
});

it('renders the generated weeks with the current one marked as such', function (): void {
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());

    $weeks = planPageAssembler()->weeks($user, Carbon::today());
    $current = nonNull(collect($weeks)->firstWhere('type', 'current'));

    expect($weeks)->not->toBeEmpty()
        ->and($current['week_start'])->toBe(Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString())
        ->and($current['days'])->toHaveCount(7);
});

it('ships a recommendation token on today only and no readiness assessment beside it', function (): void {
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());

    $days = assemblerPlannedDays(planPageAssembler()->weeks($user, Carbon::today()));
    $withToken = $days->filter(fn (array $day): bool => array_key_exists('recommendation_token', $day));
    $todayToken = arrayOf($withToken->first())['recommendation_token'] ?? null;

    expect($days->count())->toBeGreaterThan(28)
        ->and($withToken->pluck('date')->all())->toBe([Carbon::today()->toDateString()])
        ->and(is_string($todayToken) && $todayToken !== '')->toBeTrue()
        ->and($days->contains(fn (array $day): bool => array_key_exists('readiness_assessment', $day)))->toBeFalse();
});

it('hands out the token of any other day on request, carrying the snapshot the page would have', function (): void {
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $tomorrow = Carbon::today()->addDay()->toDateString();

    $token = planPageAssembler()->recommendationToken($user, Carbon::today(), $tomorrow);
    $payload = arrayOf(json_decode(Crypt::decryptString(is_string($token) ? $token : throw new InvalidArgumentException('No token for tomorrow.')), true, flags: JSON_THROW_ON_ERROR));
    $tomorrowDay = assemblerPlannedDays(planPageAssembler()->weeks($user, Carbon::today()))->firstWhere('date', $tomorrow);

    expect($payload['user_id'])->toBe($user->id)
        ->and($payload['date'])->toBe($tomorrow)
        ->and(arrayOf($payload['original'])['session_type'])->toBe(arrayOf($tomorrowDay)['session_type']);
});

it('has no token for a date that is not a day of the plan or not a date at all', function (): void {
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect(planPageAssembler()->recommendationToken($user, Carbon::today(), Carbon::today()->addYears(2)->toDateString()))->toBeNull()
        ->and(planPageAssembler()->recommendationToken($user, Carbon::today(), '2026-02-30'))->toBeNull()
        ->and(planPageAssembler()->recommendationToken($user, Carbon::today(), 'tomorrow'))->toBeNull();
});

it('reads the briefing context once for the weeks and the season summary', function (): void {
    $assembler = planPageAssembler();
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $today = Carbon::today();
    $assembler->season($user, $today);
    DB::flushQueryLog();
    DB::enableQueryLog();

    $assembler->weeks($user, $today);
    $assembler->seasonSummary($user, $today);

    $stressReads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], '`activity_details`.`has_heartrate`'))->count();
    DB::disableQueryLog();

    expect($stressReads)->toBe(1);
});

it('offers the same edit actions and move targets as scanning every row per day', function (): void {
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $rows = PlannedSession::query()->where('user_id', $user->id)->orderBy('date')->get();
    $today = Carbon::today();

    $days = assemblerPlannedDays(planPageAssembler()->weeks($user, $today));

    expect($days->count())->toBeGreaterThan(28);
    foreach ($days as $day) {
        $row = nonNull($rows->first(fn (PlannedSession $r): bool => $r->date->toDateString() === $day['date']));
        [$from, $to] = SessionEditRules::window($row->date);
        $window = $rows->filter(fn (PlannedSession $r): bool => $r->date->betweenIncluded($from, $to));
        $statusValue = $day['status'];
        $status = is_string($statusValue) ? PlannedSessionStatus::from($statusValue) : throw new InvalidArgumentException('Day status is not a string.');
        $targets = SessionEditRules::canMoveFrom($row, $status, $today) ? SessionEditRules::moveTargets($row, $window, [], $today) : [];

        expect($day['move_targets'])->toBe($targets)
            ->and(data_get($day, 'actions.move'))->toBe($targets !== []);
    }
    expect($days->contains(fn (array $day): bool => data_get($day, 'actions.move') === true && $day['move_targets'] !== []))->toBeTrue();
});

it('renders ran_anyway true for a past, unscored rest day with a logged run', function (): void {
    $user = assemblerAthlete();
    $restDay = Carbon::today()->subWeek();
    PlannedSession::factory()->for($user)->create([
        'date' => $restDay->toDateString(),
        'session_type' => SessionType::Rest,
    ]);
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $restDay->copy()->setTime(7, 0),
        'distance' => 5_000.0,
    ]);

    $day = nonNull(assemblerPlannedDays(planPageAssembler()->weeks($user, Carbon::today()))->firstWhere('date', $restDay->toDateString()));

    expect($day['status'])->toBe('done')
        ->and($day['ran_anyway'])->toBeTrue();
});

it('renders a week older than the loaded window the way the window renders its weeks', function (): void {
    $user = assemblerAthlete();
    $restDay = Carbon::parse('2026-07-08');
    PlannedSession::factory()->for($user)->create(['date' => '2026-07-07', 'session_type' => SessionType::Easy]);
    PlannedSession::factory()->for($user)->create(['date' => $restDay->toDateString(), 'session_type' => SessionType::Rest]);
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $restDay->copy()->setTime(7, 0),
        'distance' => 5_000.0,
    ]);

    $week = nonNull(planPageAssembler()->pastWeek($user, Carbon::today(), '2026-07-06'));
    $day = arrayOf(collect(arrayOf($week['days']))->firstWhere('date', $restDay->toDateString()));

    expect($week['week_start'])->toBe('2026-07-06')
        ->and($week['type'])->toBe('history')
        ->and($week['days'])->toHaveCount(2)
        ->and($day['status'])->toBe('done')
        ->and($day['ran_anyway'])->toBeTrue();
});

it('ships no token on a past week and hands out a day of it on request', function (): void {
    $user = assemblerAthlete();
    PlannedSession::factory()->for($user)->create(['date' => '2026-07-07', 'session_type' => SessionType::Easy]);

    $week = nonNull(planPageAssembler()->pastWeek($user, Carbon::today(), '2026-07-06'));
    $token = planPageAssembler()->recommendationToken($user, Carbon::today(), '2026-07-07');

    expect(array_key_exists('recommendation_token', arrayOf(arrayOf($week['days'])[0])))->toBeFalse()
        ->and(arrayOf(json_decode(Crypt::decryptString(is_string($token) ? $token : throw new InvalidArgumentException('No token for the past day.')), true, flags: JSON_THROW_ON_ERROR))['date'])->toBe('2026-07-07');
});

it('loads no past week for a week the window holds, a later one, a non-Monday or an unreadable date', function (string $weekStart): void {
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    PlannedSession::factory()->for($user)->create(['date' => '2026-07-07', 'session_type' => SessionType::Easy]);

    expect(planPageAssembler()->pastWeek($user, Carbon::today(), $weekStart))->toBeNull();
})->with(['2026-07-20', '2026-08-10', '2026-07-07', '2026-02-30', 'last week', '']);

it('loads no past week the athlete had nothing planned in', function (): void {
    expect(planPageAssembler()->pastWeek(assemblerAthlete(), Carbon::today(), '2026-07-06'))->toBeNull();
});

/** A tempo day eased to easy at 00:01, distance held: the Plan row leads with the easy run, tempo as context. */
it('leads the Plan row today with a tempo day eased to easy, tempo only as context', function (): void {
    $user = assemblerAthlete();
    $row = PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Tempo,
    ]);
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $storedKm = PlanRenderer::coreKmForSession($row, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km']);
    $row->update(['clamped_km' => $storedKm]);

    $day = assemblerCurrentDays(planPageAssembler(), $user)[0];

    expect($day['session_type'])->toBe('easy')
        ->and($day['distance_km'])->toBe($storedKm)
        ->and(data_get($day, 'eased_from.session_type'))->toBe('tempo')
        ->and(data_get($day, 'eased_from.voice'))->not->toBeNull();
});

it('holds todays advisory clamp while a demanding run awaits hydration, then applies its evidence', function (): void {
    $user = assemblerAthlete();
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => Carbon::today()->endOfWeek(Carbon::SUNDAY)->toDateString(),
        'form_status' => 'overreaching',
        'monotony' => 1.0,
    ]);
    $stored = PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Interval,
        'pinned' => false,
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

    $held = assemblerCurrentDays(planPageAssembler(), $user)[0];

    $activity->update(['ingest_state' => IngestState::Detailed]);
    app()->forgetScopedInstances();

    $resumed = assemblerCurrentDays(app(PlanPageAssembler::class), $user)[0];

    expect($held['eased_from'])->toBeNull()
        ->and($resumed['session_type'])->toBe('easy')
        ->and(assemblerShownReadiness($resumed)['reasons'])->toContain('demanding_session_within_24h')
        ->and($stored->refresh()->session_type)->toBe(SessionType::Interval)
        ->and($stored->refresh()->pinned)->toBeFalse();
});

it('gives a race day the athlete has already run no advice to step down', function (): void {
    $user = assemblerAthlete();
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
        'pinned' => true,
    ]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => Carbon::today()->setHour(6),
        'distance' => 2_000,
    ]);

    $day = assemblerCurrentDays(planPageAssembler(), $user)[0];

    expect($day['session_type'])->toBe('race')
        ->and($day['advice_note'])->toBeNull();
});

it('reports the baseline session count the plan is built on', function (): void {
    expect(planPageAssembler()->sessionsPerWeek(assemblerAthlete(), Carbon::today()))->toBeGreaterThan(0);
});

it('asks for no cooldown when the athlete has not just replanned', function (): void {
    expect(planPageAssembler()->regenerateCooldownSeconds(assemblerAthlete()))->toBeNull();
});

/**
 * A plan generated mid-week only stores rows from that day on, so its week
 * target sums three days, so the completed figure must not be subtracted from
 * the calendar Monday — that would deduct everything the athlete ran before the
 * plan existed from a target that never included it.
 */
it('measures the week already run from the first planned day, not the calendar Monday', function (): void {
    Carbon::setTestNow('2026-08-14 08:00:00'); // Friday
    $user = assemblerAthlete();

    foreach ([['2026-08-14', SessionType::Easy], ['2026-08-15', SessionType::Tempo], ['2026-08-16', SessionType::Long]] as [$date, $type]) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'session_type' => $type,
            'volume_multiplier' => 1.0,
        ]);
    }

    // Monday to Thursday, before the plan existed.
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-08-11 07:00'),
        'distance' => 12_400.0,
    ]);

    $days = assemblerCurrentDays(planPageAssembler(), $user);

    $sunday = collect($days)->firstOrFail(fn (array $day): bool => $day['date'] === '2026-08-16');

    expect($sunday['distance_km'])->toBe($sunday['asked_km']);
});

it('counts a pinned day already run once, not as both pinned and completed volume', function (): void {
    Carbon::setTestNow('2026-08-13 08:00:00'); // Thursday
    $user = assemblerAthlete();

    foreach ([
        ['2026-08-10', SessionType::Rest, false],
        ['2026-08-11', SessionType::Easy, true],
        ['2026-08-12', SessionType::Rest, true],
        ['2026-08-13', SessionType::Tempo, true],
        ['2026-08-14', SessionType::Rest, false],
        ['2026-08-15', SessionType::Easy, false],
        ['2026-08-16', SessionType::Long, false],
    ] as [$date, $type, $pinned]) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'session_type' => $type,
            'volume_multiplier' => 1.0,
            'pinned' => $pinned,
        ]);
    }

    $dayOn = fn (string $date): array => collect(assemblerCurrentDays(planPageAssembler(), $user))
        ->firstOrFail(fn (array $day): bool => $day['date'] === $date);

    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-08-11 06:00'),
        'distance' => Numeric::float($dayOn('2026-08-11')['asked_km']) * 1000,
    ]);

    $saturday = $dayOn('2026-08-15');

    expect($saturday['distance_km'])->toBe($saturday['asked_km']);
});

it('trims only the easy days when the week runs ahead, never the long run', function (): void {
    Carbon::setTestNow('2026-08-13 08:00:00'); // Thursday
    $user = assemblerAthlete();

    foreach ([
        ['2026-08-11', SessionType::Easy],
        ['2026-08-13', SessionType::Rest],
        ['2026-08-15', SessionType::Easy],
        ['2026-08-16', SessionType::Long],
    ] as [$date, $type]) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'session_type' => $type,
            'volume_multiplier' => 1.0,
        ]);
    }

    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse('2026-08-11 06:00'),
        'distance' => 20_000.0,
        'moving_time' => null,
    ]);

    $days = collect(assemblerCurrentDays(planPageAssembler(), $user))->keyBy('date');

    $long = nonNull($days['2026-08-16']);
    $easy = nonNull($days['2026-08-15']);

    expect($long['distance_km'])->toBe($long['asked_km'])
        ->and(nonNull($easy['distance_km']))->toBeLessThan(Numeric::float(nonNull($easy['asked_km'])));
});

function freshAssembler(): PlanPageAssembler
{
    app()->forgetScopedInstances();

    return app(PlanPageAssembler::class);
}

/** @param  array<string, mixed>  $attributes */
function assemblerPastRace(User $user, array $attributes): RaceGoal
{
    return RaceGoal::factory()->for($user)->completed()->create([
        'race_date' => '2026-08-02',
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
        'outcome' => RaceOutcome::Pending,
        ...$attributes,
    ]);
}

it('reads a race more than a week out as ahead, with the days to go', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-08-18', 'distance_m' => 10_000, 'goal_time_sec' => 3_600, 'name' => 'City 10K']);

    expect(freshAssembler()->raceCard($user, Carbon::today()))->toBe([
        'state' => 'ahead',
        'race_id' => $race->id,
        'race_date' => '2026-08-18',
        'distance_m' => 10_000,
        'goal_time_sec' => 3_600,
        'name' => 'City 10K',
        'days_to_race' => 8,
        'finish_time_sec' => null,
    ]);
});

it('reads race week from seven days out down to the day before', function (string $raceDate, int $days): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => $raceDate]);

    expect(freshAssembler()->raceCard($user, Carbon::today()))
        ->toMatchArray(['state' => 'week', 'days_to_race' => $days]);
})->with([
    'seven days out' => ['2026-08-17', 7],
    'the day before' => ['2026-08-11', 1],
]);

it('reads race day on the race date', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-08-10']);

    expect(freshAssembler()->raceCard($user, Carbon::today()))
        ->toMatchArray(['state' => 'day', 'days_to_race' => 0]);
});

it('turns to race day at midnight on the app clock, not in UTC', function (): void {
    expect(config('app.timezone'))->toBe('Asia/Jakarta');
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-08-10']);

    Carbon::setTestNow(Carbon::parse('2026-08-09 23:59:59', 'Asia/Jakarta'));
    expect(nonNull(freshAssembler()->raceCard($user, Carbon::today()))['state'])->toBe('week');

    Carbon::setTestNow(Carbon::parse('2026-08-09 17:30:00', 'UTC'));
    expect(nonNull(freshAssembler()->raceCard($user, Carbon::today()))['state'])->toBe('day');
});

it('asks about a past race whose result is still pending', function (): void {
    $user = User::factory()->create();
    $race = assemblerPastRace($user, []);

    expect(freshAssembler()->raceCard($user, Carbon::today()))
        ->toMatchArray(['state' => 'result_pending', 'race_id' => $race->id, 'race_date' => '2026-08-02', 'days_to_race' => null]);
});

it('asks about a pending result ahead of the next race, but not on race day', function (): void {
    $user = User::factory()->create();
    assemblerPastRace($user, []);
    $next = RaceGoal::factory()->for($user)->create(['race_date' => '2026-08-13']);

    expect(nonNull(freshAssembler()->raceCard($user, Carbon::today()))['state'])->toBe('result_pending');

    $next->update(['race_date' => '2026-08-10']);
    expect(nonNull(freshAssembler()->raceCard($user, Carbon::today()))['state'])->toBe('day');
});

it('asks only about the most recent past race', function (): void {
    $user = User::factory()->create();
    assemblerPastRace($user, ['race_date' => '2026-07-05']);
    assemblerPastRace($user, ['race_date' => '2026-08-02', 'outcome' => RaceOutcome::DidNotRun]);

    expect(freshAssembler()->raceCard($user, Carbon::today()))->toBeNull();
});

it('shows a confirmed result for seven days after it was recorded, while no race is set', function (string $recordedAt, ?string $state): void {
    $user = User::factory()->create();
    assemblerPastRace($user, ['outcome' => RaceOutcome::Confirmed, 'finish_time_sec' => 2_921, 'outcome_recorded_at' => $recordedAt]);

    expect(freshAssembler()->raceCard($user, Carbon::today())['state'] ?? null)->toBe($state);
})->with([
    'recorded today' => ['2026-08-10 07:00:00', 'result_recorded'],
    'recorded six days ago' => ['2026-08-04 00:00:00', 'result_recorded'],
    'recorded seven days ago' => ['2026-08-03 23:59:59', null],
]);

it('carries the finish time only for a recorded result', function (): void {
    $user = User::factory()->create();
    assemblerPastRace($user, ['outcome' => RaceOutcome::Confirmed, 'finish_time_sec' => 2_921, 'outcome_recorded_at' => '2026-08-09 07:00:00']);

    expect(freshAssembler()->raceCard($user, Carbon::today()))
        ->toMatchArray(['state' => 'result_recorded', 'finish_time_sec' => 2_921, 'goal_time_sec' => 3_000]);
});

it('drops a recorded result once the next race is set', function (): void {
    $user = User::factory()->create();
    assemblerPastRace($user, ['outcome' => RaceOutcome::Confirmed, 'finish_time_sec' => 2_921, 'outcome_recorded_at' => '2026-08-09 07:00:00']);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-04']);

    expect(nonNull(freshAssembler()->raceCard($user, Carbon::today()))['state'])->toBe('ahead');
});

it('shows no race card with no race, or one not run, called off, or confirmed without a time', function (?array $attributes): void {
    $user = User::factory()->create();
    if ($attributes !== null) {
        assemblerPastRace($user, $attributes);
    }

    expect(freshAssembler()->raceCard($user, Carbon::today()))->toBeNull();
})->with([
    'no race at all' => [null],
    'did not run' => [['outcome_recorded_at' => '2026-08-09 07:00:00', 'outcome' => RaceOutcome::DidNotRun]],
    'cancelled' => [['outcome_recorded_at' => '2026-08-09 07:00:00', 'outcome' => RaceOutcome::Cancelled]],
    'confirmed without a time' => [['outcome_recorded_at' => '2026-08-09 07:00:00', 'outcome' => RaceOutcome::Confirmed, 'finish_time_sec' => null]],
    'called off with its date still ahead' => [['race_date' => '2026-09-06', 'outcome' => RaceOutcome::Cancelled]],
]);

it('serves the supported time only for a race ahead', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-04', 'distance_m' => 10_000]);
    seedConfirmedEffort($user, 5_000, 1_320, Carbon::parse('2026-08-01'));

    $supported = freshAssembler()->raceSupportedTimeSec($user, Carbon::today());

    expect($supported)->toBeInt()->toBeGreaterThan(0)
        ->and($supported)->toBe(app(RaceAmbitionAssessor::class)->assess($user, $race)->supportedTimeSec);

    $race->update(['race_date' => '2026-08-14']);
    expect(freshAssembler()->raceSupportedTimeSec($user, Carbon::today()))->toBeNull();
});

it('offers the best race-day run only while a result is pending', function (): void {
    $user = User::factory()->create();
    $race = assemblerPastRace($user, []);
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => '2026-08-02 06:30:00', 'distance' => 10_080.0, 'elapsed_time' => 2_921, 'moving_time' => 2_900]);

    expect(freshAssembler()->raceOutcomeCandidate($user, Carbon::today()))
        ->toMatchArray(['activity_id' => $activity->id, 'distance_m' => 10_080.0, 'elapsed_time_sec' => 2_921]);

    $race->update(['outcome' => RaceOutcome::DidNotRun]);
    expect(freshAssembler()->raceOutcomeCandidate($user, Carbon::today()))->toBeNull();
});

it('builds the readiness context once on a live clamp day', function (): void {
    $user = assemblerAthlete();
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-08-09', 'runs' => 4, 'distance_km' => 30.0]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-08-16', 'form_status' => 'overreaching', 'monotony' => 1.0]);
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->toDateString(), 'session_type' => SessionType::Interval]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed())->create([
        'start_date_local' => Carbon::today()->copy()->subDay()->setTime(12, 0),
        'elapsed_time' => 3600,
        'distance' => 10_000,
        'has_heartrate' => true,
        'trimp_edwards' => 130.0,
        'stream_summary' => ['time_in_zone_min' => ['Z2' => 20, 'Z4' => 12]],
    ]);
    $fresh = nonNull(app(ClampNarrationContext::class)->forUserOn($user->id, Carbon::today()));
    app()->forgetScopedInstances();
    $lastWeekReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$lastWeekReads): void {
        $lastWeekReads += str_contains($query->sql, 'as total_distance') ? 1 : 0;
    });

    $today = assemblerCurrentDays(app(PlanPageAssembler::class), $user)[0];

    expect($fresh['decision_source'])->toBe('live')
        ->and(data_get($today, 'eased_from.voice'))->toBe(ReadinessClamp::clampLine(SessionType::Interval, SessionType::Easy, $fresh['readiness_reasons']))
        ->and($lastWeekReads)->toBe(1);
});

it('sizes the prescription to date from the plan window it already read', function (): void {
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $currentWeekReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$currentWeekReads, $user): void {
        $currentWeekReads += str_starts_with($query->sql, 'select * from `planned_sessions`') && $query->bindings === [$user->id, '2026-08-10', '2026-08-16'] ? 1 : 0;
    });

    planPageAssembler()->weeks($user, Carbon::today());

    expect($currentWeekReads)->toBe(0);
});

it('offers today\'s eased interval back, then shows it as written once the athlete is ready', function (): void {
    $user = assemblerAthlete();
    seedDemandingRunYesterday($user);
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->toDateString(), 'session_type' => SessionType::Interval]);
    $week = PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-08-10']);

    $offered = assemblerCurrentDays(planPageAssembler(), $user)[0];

    expect($offered['session_type'])->toBe('easy')
        ->and(data_get($offered, 'override.kind'))->toBe('readiness_ease')
        ->and(data_get($offered, 'override.state'))->toBe('offered')
        ->and(data_get($offered, 'override.label'))->toBe("i'm ready")
        ->and(data_get($offered, 'override.reason'))->toBe(ReadinessClamp::noteFor(SessionType::Interval, ReadinessCeiling::ModerateOk, ['demanding_session_within_24h']));

    $week->update(['override_kind' => PlanOverrideKind::ReadinessEase, 'override_date' => Carbon::today()->toDateString(), 'overridden_at' => Carbon::now('UTC')]);
    $taken = assemblerCurrentDays(freshAssembler(), $user)[0];
    $token = Crypt::decryptString(is_string($taken['recommendation_token']) ? $taken['recommendation_token'] : '');

    expect($taken['session_type'])->toBe('interval')
        ->and($taken['eased_from'])->toBeNull()
        ->and($taken['advice_note'])->toBeNull()
        ->and($taken['override'])->toBe(['kind' => 'readiness_ease', 'state' => 'taken', 'note' => QualityOverride::TAKEN_NOTE, 'undoable' => true])
        ->and(data_get(json_decode($token, true, flags: JSON_THROW_ON_ERROR), 'effective.session_type'))->toBe('interval');
});

it('offers no override to the demo athlete', function (): void {
    $user = assemblerAthlete();
    $user->update(['is_demo' => true]);
    seedDemandingRunYesterday($user);
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->toDateString(), 'session_type' => SessionType::Interval]);
    PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-08-10']);

    expect(assemblerCurrentDays(planPageAssembler(), $user)[0]['override'])->toBeNull();
});

it('eases today again under a taken readiness override once the ceiling drops below moderate', function (): void {
    $user = assemblerAthlete();
    seedDemandingRunYesterday($user);
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->toDateString(), 'session_type' => SessionType::Interval]);
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => '2026-08-10',
        'override_kind' => PlanOverrideKind::ReadinessEase,
        'override_date' => Carbon::today()->toDateString(),
        'overridden_at' => Carbon::now('UTC'),
    ]);
    seedShortRunToday($user);

    $day = assemblerCurrentDays(planPageAssembler(), $user)[0];

    expect($day['session_type'])->toBe('easy')
        ->and(data_get($day, 'eased_from.session_type'))->toBe('interval')
        ->and(data_get($day, 'override.state'))->toBe('taken');
});

it('shows the current week\'s hard-minute wallet against its locked cap, and none on other weeks', function (): void {
    Carbon::setTestNow('2026-08-12 09:00:00');
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    PlanAdaptation::query()->where('user_id', $user->id)->where('week_start', '2026-08-10')->update(['hard_cap_minutes' => 60]);
    PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', ['2026-08-10', '2026-08-16'])->update(['prescribed_hard_minutes' => 0]);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-08-14')->update(['prescribed_hard_minutes' => 20]);
    PlannedSession::query()->where('user_id', $user->id)->whereDate('date', '2026-08-15')->update(['prescribed_hard_minutes' => 10, 'skipped' => true]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => '2026-08-11 07:00:00',
        'elapsed_time' => 3000,
        'stream_summary' => ['time_in_zone_min' => ['Z1' => 0, 'Z2' => 35, 'Z3' => 15, 'Z4' => 0, 'Z5' => 0]],
    ]);

    $weeks = collect(planPageAssembler()->weeks($user, Carbon::today()));

    expect(nonNull($weeks->firstWhere('type', 'current'))['hard_budget'])->toBe(['cap_minutes' => 60, 'spent_minutes' => 15, 'booked_minutes' => 20, 'left_minutes' => 25])
        ->and($weeks->where('type', '!=', 'current')->pluck('hard_budget')->filter()->all())->toBe([]);
});

it('builds the hard-minute wallet for the page but not for a recommendation token', function (): void {
    Carbon::setTestNow('2026-08-12 09:00:00');
    $user = assemblerAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    PlanAdaptation::query()->where('user_id', $user->id)->where('week_start', '2026-08-10')->update(['hard_cap_minutes' => 60]);
    $weekStart = Carbon::parse('2026-08-10');
    $walletReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$walletReads, $weekStart): void {
        $since = $query->bindings[1] ?? null;
        if (str_contains($query->sql, 'has_heartrate') && $since instanceof DateTimeInterface && $weekStart->equalTo($since)) {
            $walletReads++;
        }
    });

    planPageAssembler()->recommendationToken($user, Carbon::today(), Carbon::today()->toDateString());
    $tokenReads = $walletReads;
    $weeks = collect(planPageAssembler()->weeks($user, Carbon::today()));

    expect($tokenReads)->toBe(0)
        ->and($walletReads)->toBe(1)
        ->and(nonNull($weeks->firstWhere('type', 'current'))['hard_budget'])->not->toBeNull();
});

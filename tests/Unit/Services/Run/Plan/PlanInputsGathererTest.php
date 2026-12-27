<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\FallOffTilt;
use App\Enums\IntentVerdict;
use App\Enums\PaceBand;
use App\Enums\AdaptationReason;
use App\Enums\PlanOverrideKind;
use App\Enums\PlanPhase;
use App\Enums\PlannedSessionStatus;
use App\Enums\RaceAmbitionState;
use App\Enums\SessionType;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\PerformanceEvidence;
use App\Models\PersonalRecord;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\PlanInputsGatherer;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\TrainingBaseline;
use App\Services\Run\Plan\RaceAmbitionAssessor;
use App\Services\Run\Metrics\PersonalRecords;
use App\Services\Run\Metrics\VdotEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-07 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function planInputsGatherer(): PlanInputsGatherer
{
    return app(PlanInputsGatherer::class);
}

it('budgets actual marathon-band minutes without escalating threshold readiness stress', function (): void {
    $user = gathererAthlete();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => '2026-09-06 07:00', 'elapsed_time' => 3600,
        'stream_summary' => ['time_in_zone_min' => ['Z1' => 0, 'Z2' => 30, 'Z3' => 30, 'Z4' => 0, 'Z5' => 0]],
    ]);
    expect(planInputsGatherer()->forUser($user, Carbon::today())->actualSessions)->toBe([
        ['date' => '2026-09-06', 'duration_minutes' => 60, 'hard_minutes' => 30.0, 'demanding' => true],
    ]);
});

it('requires six recent consistent running weeks and credible paces for two-run quality', function (): void {
    $user = User::factory()->create();
    $weeks = collect(range(0, 5))->map(fn (int $offset) => WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => Carbon::today()->subDay()->subWeeks($offset), 'runs' => 2, 'distance_km' => 12.0,
    ]));
    expect(planInputsGatherer()->forUser($user, Carbon::today())->twoRunQualityEligible)->toBeFalse();
    PersonalRecord::factory()->for($user)->create(['category' => '10km', 'value_sec' => 3000, 'set_at' => Carbon::today()]);
    seedConfirmedEffort($user, 10_000, 3000, Carbon::today());
    app(VdotEstimator::class)->forget($user);
    expect(planInputsGatherer()->forUser($user, Carbon::today())->twoRunQualityEligible)->toBeTrue();
    nonNull($weeks->last())->update(['runs' => 1]);
    expect(planInputsGatherer()->forUser($user, Carbon::today())->twoRunQualityEligible)->toBeFalse();
});

it('removes skipped prescriptions from workload and restores them only after unskipping', function (): void {
    $user = gathererAthlete();
    $session = PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-09', 'session_type' => SessionType::Tempo,
        'skipped' => true, 'prescribed_hard_minutes' => 20, 'prescribed_pace_band' => PaceBand::Threshold,
    ]);
    expect(planInputsGatherer()->forUser($user, Carbon::today())->fixedSessions)->not->toHaveKey('2026-09-09');
    $session->update(['skipped' => false, 'pinned' => true]);
    expect(planInputsGatherer()->forUser($user, Carbon::today())->fixedSessions)->toHaveKey('2026-09-09');
});

function gathererAthlete(): User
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

it('looks trial evidence up at 5K for a half marathon goal while there is no supported time', function (): void {
    $user = gathererAthlete();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 21_098, 'goal_time_sec' => 7_200]);
    PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => null, 'kind' => 'test', 'distance_m' => 5_000, 'elapsed_time_sec' => 1_500,
        'performed_on' => '2026-09-01', 'confirmed_at' => Carbon::parse('2026-09-01'),
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->timeTrialAimSec)->toBeNull()
        ->and($inputs->timeTrialEvidenceDates)->toBe(['2026-09-01']);
});

it('aims a half marathon athlete with no quality slot at a 5K, and one with a slot at the supported 10K', function (int $sessions, int $distanceM): void {
    $user = gathererAthlete();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => '2026-08-30 07:00:00', 'distance' => 12_000.0]);
    TrainingPreference::query()->create(['user_id' => $user->id, 'sessions_per_week' => $sessions]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 21_098, 'goal_time_sec' => 7_200]);
    seedConfirmedEffort($user, 5_000, 1_500, Carbon::today()->subWeeks(2));

    expect(planInputsGatherer()->forUser($user, Carbon::today())->timeTrialAimSec)->toBe(trialAimAt($user, $distanceM));
})->with([
    'two runs, no quality slot' => [2, 5_000],
    'four runs' => [4, 10_000],
]);

function halfAthleteWithLongestRun(float $longestKm): User
{
    $user = gathererAthlete();
    TrainingPreference::query()->create(['user_id' => $user->id, 'sessions_per_week' => 4]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 21_098, 'goal_time_sec' => 7_200]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => '2026-08-30 07:00:00', 'distance' => $longestKm * 1000]);
    seedConfirmedEffort($user, 5_000, 1_500, Carbon::parse('2026-08-24'));
    seedConfirmedEffort($user, 10_000, 3_150, Carbon::parse('2026-08-27'));

    return $user;
}

function supportedTimeAt(User $user, int $distanceM): int
{
    return (int) round((float) app(VdotEstimator::class)->raceTimeForVdot(nonNull(app(VdotEstimator::class)->estimate($user, Carbon::today()))['vdot'], $distanceM));
}

function trialAimAt(User $user, int $distanceM): int
{
    $estimate = nonNull(app(VdotEstimator::class)->estimate($user, Carbon::today()));

    return $distanceM === 5_000
        ? (int) round((float) app(VdotEstimator::class)->raceTimeForVdot($estimate['quality_vdot'], $distanceM))
        : supportedTimeAt($user, $distanceM);
}

it('aims a half marathon athlete\'s trial at 5K, and looks its evidence up there, until the single-run cap holds a 10K', function (float $longestKm, int $distanceM, string $evidenceOn): void {
    $user = halfAthleteWithLongestRun($longestKm);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->timeTrialAimSec)->toBe(trialAimAt($user, $distanceM))
        ->and($inputs->timeTrialEvidenceDates)->toBe([$evidenceOn]);
})->with([
    'longest run 9 km, cap 9.9 km' => [9.0, 5_000, '2026-08-24'],
    'longest run 9.1 km, cap 10 km' => [9.1, 10_000, '2026-08-27'],
]);

it('aims a 5K trial at the fitness the interval and threshold paces use when a slow 10K holds the supported time down', function (): void {
    $user = gathererAthlete();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000, 'goal_time_sec' => 3_540]);
    seedConfirmedEffort($user, 10_000, 3_817, Carbon::today()->subWeeks(15));
    seedConfirmedEffort($user, 5_000, 1_740, Carbon::today()->subWeeks(8));
    $estimate = nonNull(app(VdotEstimator::class)->estimate($user, Carbon::today()));

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($estimate['quality_vdot'])->toBeGreaterThan($estimate['vdot'])
        ->and($inputs->timeTrialAimSec)->toEqualWithDelta(1_740, 5)
        ->and($inputs->timeTrialAimSec)->toBeLessThan(supportedTimeAt($user, 5_000));
});

it('re-aims a later week\'s trial at the 10K, with its evidence, once that week\'s single-run cap holds it', function (): void {
    $user = halfAthleteWithLongestRun(8.0);
    $season = app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    $known = planInputsGatherer()->forSeason($user, Carbon::today(), $season);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => '2026-09-10 07:00:00', 'distance' => 9_500.0]);
    app()->forgetScopedInstances();

    $later = planInputsGatherer()->atWeek($user, Carbon::parse('2026-09-14'), $season, $known);

    expect($known->timeTrialAimSec)->toBe(trialAimAt($user, 5_000))
        ->and($known->timeTrialEvidenceDates)->toBe(['2026-08-24'])
        ->and($later->timeTrialAimSec)->toBe(supportedTimeAt($user, 10_000))
        ->and($later->timeTrialEvidenceDates)->toBe(['2026-08-27']);
});

it('opens a season for an athlete who does not have one yet', function (): void {
    $user = gathererAthlete();

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect(Season::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($inputs->seasonStart->lte(Carbon::today()))->toBeTrue()
        ->and($inputs->userId)->toBe($user->id);
});

it('reads the active race and what it projects to take this athlete', function (): void {
    $user = gathererAthlete();
    RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-10-31',
        'distance_m' => 10_000,
        'goal_time_sec' => 3_540,
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->raceDate?->toDateString())->toBe('2026-10-31')
        ->and($inputs->raceDistanceM)->toBe(10_000.0)
        ->and($inputs->isSelfScaled())->toBeFalse();
});

it('leaves the plan self-scaled when no race is set', function (): void {
    $inputs = planInputsGatherer()->forUser(gathererAthlete(), Carbon::today());

    expect($inputs->raceDate)->toBeNull()
        ->and($inputs->raceDistanceM)->toBeNull()
        ->and($inputs->projectedRaceSeconds)->toBeNull()
        ->and($inputs->isSelfScaled())->toBeTrue();
});

it('carries the weekdays the athlete chose to run on', function (): void {
    $user = gathererAthlete();
    TrainingPreference::query()->create([
        'user_id' => $user->id,
        'experience_level' => ExperienceLevel::Experienced,
        'sessions_per_week' => 4,
        'run_days' => [1, 3, 5, 6],
        'long_run_day' => 6,
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->runDays)->toBe([1, 3, 5, 6])
        ->and($inputs->longRunDay)->toBe(6)
        ->and($inputs->sessionsPerWeek)->toBe(4);
});

it('collects fixed session prescriptions across the horizon without making past dates writable', function (): void {
    Carbon::setTestNow('2026-09-09 08:00:00');
    $user = gathererAthlete();
    $yesterday = Carbon::today()->subDay()->toDateString();
    $tomorrow = Carbon::today()->addDay()->toDateString();
    $inTwoDays = Carbon::today()->addDays(2)->toDateString();
    $monday = Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString();
    $nextWeek = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeek()->addDay()->toDateString();

    PlannedSession::factory()->for($user)->create([
        'date' => $monday,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
    ]);
    PlannedSession::factory()->for($user)->pinned()->create([
        'date' => $yesterday,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 18,
        'prescribed_pace_band' => PaceBand::Interval,
    ]);
    PlannedSession::factory()->for($user)->create(['date' => $tomorrow, 'pinned' => true]);
    PlannedSession::factory()->for($user)->create(['date' => $inTwoDays, 'status' => PlannedSessionStatus::Done]);
    PlannedSession::factory()->for($user)->pinned()->create([
        'date' => $nextWeek,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 18,
        'prescribed_pace_band' => PaceBand::Interval,
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect(array_keys($inputs->pinnedDates))->toBe([$tomorrow, $nextWeek])
        ->and(array_keys($inputs->settledDates))->toBe([$inTwoDays])
        ->and($inputs->fixedSessions)->toBe([
            $tomorrow => [
                'session_type' => SessionType::Easy,
                'prescribed_hard_minutes' => 0,
                'prescribed_pace_band' => null,
            ],
            $inTwoDays => [
                'session_type' => SessionType::Easy,
                'prescribed_hard_minutes' => 0,
                'prescribed_pace_band' => null,
            ],
            $nextWeek => [
                'session_type' => SessionType::Interval,
                'prescribed_hard_minutes' => 18,
                'prescribed_pace_band' => PaceBand::Interval,
            ],
        ]);
});

it('states what the adapter decided about the week being planned', function (): void {
    $inputs = planInputsGatherer()->forUser(gathererAthlete(), Carbon::today());

    expect($inputs->adaptation)->toHaveKeys(['reason', 'deload', 'quality_delta', 'adherence_pct', 'stimulus_adherence_pct']);
});

it('uses each historical row race context when finding comparable hard work', function (): void {
    $user = gathererAthlete();
    RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-10-31',
        'distance_m' => 42_195,
        'goal_time_sec' => 14_400,
    ]);

    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->subDay(),
        'session_type' => 'tempo',
        'status' => PlannedSessionStatus::Done,
        'intent_verdict' => IntentVerdict::Hit,
        'intent_evidence' => ['advice_history' => 'shown', 'quality_progression' => 'eligible'],
        'prescribed_hard_minutes' => 20,
        'prescription_race_context' => null,
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->recentPrescriptions)->toHaveKey('tempo')
        ->and($inputs->recentPrescriptions)->not->toHaveKey('race_tempo');
});

it('does not progress hard minutes from a hit without shown-advice history', function (): void {
    $user = gathererAthlete();

    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->subDay(),
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Done,
        'intent_verdict' => IntentVerdict::Hit,
        'intent_evidence' => ['advice_history' => 'unknown'],
        'prescribed_hard_minutes' => 20,
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->recentPrescriptions)->not->toHaveKey('tempo');
});

it('reads progression from the last session before the taper, not from a taper session', function (string $family, SessionType $type, ?array $raceContext): void {
    $user = gathererAthlete();
    $session = static fn (int $daysAgo, PlanPhase $phase, int $minutes, IntentVerdict $verdict): PlannedSession => PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->subDays($daysAgo),
        'phase' => $phase,
        'session_type' => $type,
        'status' => PlannedSessionStatus::Done,
        'intent_verdict' => $verdict,
        'intent_evidence' => ['advice_history' => 'shown', 'quality_progression' => 'eligible'],
        'prescribed_hard_minutes' => $minutes,
        'prescription_race_context' => $raceContext,
    ]);
    $session(17, PlanPhase::Peak, 16, IntentVerdict::Hit);
    $session(10, PlanPhase::Taper, 8, IntentVerdict::TooHard);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->recentPrescriptions[$family])->toBe(['verdict' => IntentVerdict::Hit, 'hard_minutes' => 16]);
})->with([
    ['goal_pace', SessionType::Tempo, ['kind' => '10k', 'distance_m' => 10_000, 'goal_pace_sec_per_km' => 370, 'band' => 'unsupported']],
    ['race_tempo', SessionType::Tempo, ['kind' => 'marathon', 'distance_m' => 42_195, 'goal_pace_sec_per_km' => 370]],
    ['race_long', SessionType::Long, ['kind' => 'marathon', 'distance_m' => 42_195, 'goal_pace_sec_per_km' => 370]],
    ['tempo', SessionType::Tempo, null],
    ['interval', SessionType::Interval, null],
]);

it('ignores a newer unknown-history overreach and keeps the latest shown quality grade', function (): void {
    $user = gathererAthlete();

    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->subDays(2),
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Done,
        'intent_verdict' => IntentVerdict::Hit,
        'intent_evidence' => ['advice_history' => 'shown', 'quality_progression' => 'eligible'],
        'prescribed_hard_minutes' => 20,
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->subDay(),
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Overreached,
        'intent_verdict' => IntentVerdict::TooHard,
        'intent_evidence' => ['advice_history' => 'unknown'],
        'prescribed_hard_minutes' => 26,
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->recentPrescriptions['tempo'])->toBe([
        'verdict' => IntentVerdict::Hit,
        'hard_minutes' => 20,
    ]);
});

it('does not progress the abandoned tempo dose from an eased tempo completed easy', function (): void {
    $user = gathererAthlete();

    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->subDay(),
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Done,
        'clamped_km' => 6.4,
        'intent_verdict' => IntentVerdict::Hit,
        'intent_evidence' => ['advice_history' => 'shown', 'effective_type' => 'easy', 'eased_from' => 'tempo', 'concern' => 'mild', 'stimulus_family' => 'easy'],
        'prescribed_hard_minutes' => 20,
    ]);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->recentPrescriptions)->not->toHaveKey('tempo');
});

it('budgets a settled eased tempo as the easy day it became, without the abandoned tempo minutes', function (): void {
    $user = gathererAthlete();
    $yesterday = Carbon::today()->subDay()->toDateString();

    PlannedSession::factory()->for($user)->create([
        'date' => $yesterday,
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Done,
        'clamped_km' => 6.4,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
        'intent_verdict' => IntentVerdict::Hit,
        'intent_evidence' => ['advice_history' => 'shown', 'effective_type' => 'easy', 'eased_from' => 'tempo', 'concern' => 'mild', 'stimulus_family' => 'easy'],
    ]);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->fixedSessions[$yesterday])->toBe([
        'session_type' => SessionType::Easy,
        'prescribed_hard_minutes' => 0,
        'prescribed_pace_band' => null,
    ]);
});

it('budgets a settled eased tempo with no shown-advice evidence by its recorded clamp', function (): void {
    $user = gathererAthlete();
    $yesterday = Carbon::today()->subDay()->toDateString();

    PlannedSession::factory()->for($user)->create([
        'date' => $yesterday,
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Done,
        'clamped_km' => 6.4,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
    ]);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->fixedSessions[$yesterday]['session_type'])->toBe(SessionType::Easy);
});

it('counts self-added hard work on a settled easy day as demanding, with its measured minutes', function (): void {
    $user = gathererAthlete();
    $yesterday = Carbon::today()->subDay()->toDateString();

    PlannedSession::factory()->for($user)->create([
        'date' => $yesterday,
        'session_type' => SessionType::Easy,
        'status' => PlannedSessionStatus::Overreached,
        'intent_verdict' => IntentVerdict::TooHard,
        'intent_evidence' => ['advice_history' => 'shown', 'effective_type' => 'easy', 'concern' => 'none', 'stimulus_family' => 'hard', 'stimulus_minutes' => 23.0, 'stimulus_source' => 'heart_rate'],
    ]);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->fixedSessions[$yesterday])->toBe([
        'session_type' => SessionType::Easy,
        'prescribed_hard_minutes' => 0,
        'prescribed_pace_band' => null,
        'hard_minutes' => 23.0,
        'demanding' => true,
    ]);
});

it('counts a controlled original tempo completed against eased advice as a demanding day', function (): void {
    $user = gathererAthlete();
    $yesterday = Carbon::today()->subDay()->toDateString();

    PlannedSession::factory()->for($user)->create([
        'date' => $yesterday,
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Overreached,
        'clamped_km' => 6.4,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
        'intent_verdict' => IntentVerdict::TooHard,
        'intent_evidence' => ['advice_history' => 'shown', 'effective_type' => 'easy', 'eased_from' => 'tempo', 'concern' => 'mild', 'original_completed' => 'controlled', 'stimulus_family' => 'tempo', 'stimulus_minutes' => 20.0, 'stimulus_source' => 'window'],
    ]);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->fixedSessions[$yesterday])->toMatchArray([
        'session_type' => SessionType::Easy,
        'prescribed_hard_minutes' => 0,
        'hard_minutes' => 20.0,
        'demanding' => true,
    ]);
});

it('sizes the race by the time the plan trains for, not a separate Riegel projection', function (): void {
    $user = gathererAthlete();
    RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-10-31',
        'distance_m' => 10_000,
        'goal_time_sec' => 3_540,
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->projectedRaceSeconds)->toBe((float) $inputs->raceGoalTimeSec);
});

it('tilts the plan only by a fitted fall-off, and only outside the neutral band', function (?int $fifteenKSec, ?FallOffTilt $expected): void {
    $user = User::factory()->create();
    seedConfirmedEffort($user, 5_000, 1_500, Carbon::today()->subWeeks(3));
    if ($fifteenKSec !== null) {
        seedConfirmedEffort($user, 15_000, $fifteenKSec, Carbon::today()->subWeeks(2));
    }

    expect(planInputsGatherer()->forUser($user, Carbon::today())->fallOffTilt)->toBe($expected);
})->with([
    'slow fall-off' => [(int) round(1_500 * 3 ** 1.13), FallOffTilt::Endurance],
    'flat fall-off' => [(int) round(1_500 * 3 ** 1.03), FallOffTilt::Speed],
    'neutral fall-off' => [(int) round(1_500 * 3 ** 1.08), null],
    'no fitted fall-off' => [null, null],
]);

it('carries the race ambition band and gap the goal-pace work is gated on, and none without a race', function (): void {
    $user = gathererAthlete();
    $withoutRace = planInputsGatherer()->forUser($user, Carbon::today());
    $race = RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-10-31',
        'distance_m' => 10_000,
        'goal_time_sec' => 3_540,
    ]);
    $inputs = planInputsGatherer()->forUser($user, Carbon::today());
    $ambition = app(RaceAmbitionAssessor::class)->assess($user, $race, Carbon::today());

    expect($withoutRace->raceAmbitionState)->toBeNull()
        ->and($withoutRace->raceAmbitionGapPct)->toBeNull()
        ->and($inputs->raceAmbitionState)->toBe($ambition->state)
        ->and($inputs->raceAmbitionGapPct)->toBe($ambition->gapPct);
});

it('carries the trial aim, the season\'s fixed trials read as run or skipped, and recent evidence at the trial distance', function (): void {
    $user = gathererAthlete();
    Season::factory()->for($user)->create(['starts_at' => '2026-08-03', 'ends_at' => '2026-10-25']);
    seedConfirmedEffort($user, 5_000, 1_500, Carbon::parse('2026-08-20'));
    seedConfirmedEffort($user, 10_000, 3_200, Carbon::parse('2026-08-25'));
    seedConfirmedEffort($user, 5_000, 1_520, Carbon::parse('2026-06-01'));
    $trial = ['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 0];
    foreach (['2026-08-18' => [], '2026-08-25' => [], '2026-09-01' => ['skipped' => true], '2026-09-10' => ['pinned' => true]] as $date => $attributes) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'session_type' => SessionType::Interval,
            'prescribed_hard_minutes' => 25,
            'prescribed_pace_band' => PaceBand::Interval,
            'prescription_race_context' => $date === '2026-08-25' ? [...$trial, 'retry' => 1] : $trial,
            ...$attributes,
        ]);
    }
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-08', 'session_type' => SessionType::Interval, 'prescription_race_context' => $trial]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => '2026-08-25 06:30:00', 'distance' => 5_000.0]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => '2026-08-28 06:00:00', 'distance' => 5_100.0, 'elapsed_time' => 1_480, 'moving_time' => 1_480,
        'stream_summary' => ['per_km' => array_map(static fn (int $km): array => ['km' => $km, 'pace' => '4:50', 'elapsed_sec' => 290, 'distance_m' => 1000], range(1, 5))],
    ]);
    app(PersonalRecords::class)->storeWholeRunRecords($user);
    $estimate = nonNull(app(VdotEstimator::class)->estimate($user, Carbon::today()));

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->timeTrialAimSec)->toBe((int) round(nonNull(app(VdotEstimator::class)->raceTimeForVdot($estimate['vdot'], 5_000))))
        ->and($inputs->timeTrials)->toBe([
            ['date' => '2026-08-18', 'retry' => false, 'baseline' => false, 'distance_m' => 5_000, 'skipped' => true],
            ['date' => '2026-08-25', 'retry' => true, 'baseline' => false, 'distance_m' => 5_000, 'skipped' => false],
            ['date' => '2026-09-01', 'retry' => false, 'baseline' => false, 'distance_m' => 5_000, 'skipped' => true],
            ['date' => '2026-09-10', 'retry' => false, 'baseline' => false, 'distance_m' => 5_000, 'skipped' => false],
        ])
        ->and($inputs->timeTrialEvidenceDates)->toBe(['2026-08-20', '2026-08-28']);
});

it('carries an unsupported goal\'s stepping-stone pace for its goal-pace work', function (): void {
    $user = gathererAthlete();
    PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => Activity::factory()->for($user)->create()->id, 'kind' => 'test', 'distance_m' => 10_000, 'elapsed_time_sec' => 3_000,
        'performed_on' => Carbon::today()->subWeek(), 'confirmed_at' => now(),
    ]);
    $race = RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-10-31',
        'distance_m' => 10_000,
        'goal_time_sec' => 2_400,
    ]);
    $inputs = planInputsGatherer()->forUser($user, Carbon::today());
    $ambition = app(RaceAmbitionAssessor::class)->assess($user, $race, Carbon::today());

    expect($inputs->raceAmbitionState)->toBe(RaceAmbitionState::Unsupported)
        ->and($inputs->raceSteppingStonePaceSecPerKm)->not->toBeNull()
        ->and($inputs->raceSteppingStonePaceSecPerKm)->toBe($ambition->steppingStonePaceSecPerKm)
        ->and($inputs->raceGoalTimeSec)->toBe($ambition->supportedTimeSec);
});

it('carries the last build quality session the season prescribed, skipping trials, other phases and today onward', function (): void {
    $user = gathererAthlete();
    $session = static fn (string $date, PlanPhase $phase, SessionType $type, int $minutes, ?array $context = null): PlannedSession => PlannedSession::factory()->for($user)->create([
        'date' => $date, 'phase' => $phase, 'session_type' => $type, 'prescribed_hard_minutes' => $minutes,
        'prescribed_pace_band' => PaceBand::Threshold, 'prescription_race_context' => $context,
    ]);
    $session('2026-08-25', PlanPhase::Build, SessionType::Tempo, 20);
    $session('2026-08-27', PlanPhase::Build, SessionType::Interval, 9);
    $session('2026-08-29', PlanPhase::Build, SessionType::Long, 30);
    $session('2026-09-01', PlanPhase::Build, SessionType::Tempo, 25, ['kind' => 'time_trial', 'distance_m' => 5000, 'aim_time_sec' => 1500]);
    $session('2026-09-03', PlanPhase::Peak, SessionType::Interval, 16);
    $session('2026-09-07', PlanPhase::Build, SessionType::Tempo, 30);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->lastBuildQualityHardMinutes)->toBe(9);
});

it('carries an ambitious goal\'s stepping-stone pace for its goal-pace work, the one the race payload shows', function (): void {
    $user = gathererAthlete();
    PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => Activity::factory()->for($user)->create()->id, 'kind' => 'test', 'distance_m' => 10_000, 'elapsed_time_sec' => 3_000,
        'performed_on' => Carbon::today()->subWeek(), 'confirmed_at' => now(),
    ]);
    $race = RaceGoal::factory()->for($user)->create([
        'race_date' => '2026-10-31',
        'distance_m' => 10_000,
        'goal_time_sec' => 2_880,
    ]);
    $inputs = planInputsGatherer()->forUser($user, Carbon::today());
    $ambition = app(RaceAmbitionAssessor::class)->assess($user, $race, Carbon::today());

    expect($inputs->raceAmbitionState)->toBe(RaceAmbitionState::Ambitious)
        ->and($inputs->raceSteppingStonePaceSecPerKm)->not->toBeNull()
        ->and($inputs->raceSteppingStonePaceSecPerKm)->toBe($ambition->steppingStonePaceSecPerKm)
        ->and($inputs->raceGoalTimeSec)->toBe(2_880);
});

it('carries the last peak goal-pace session the athlete was prescribed at the race distance, never a marathon tempo, another distance or another phase', function (): void {
    $user = gathererAthlete();
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-09-19', 'distance_m' => 10_000, 'goal_time_sec' => 3_000]);
    $session = static fn (string $date, PlanPhase $phase, int $minutes, ?array $context): PlannedSession => PlannedSession::factory()->for($user)->create([
        'date' => $date, 'phase' => $phase, 'session_type' => SessionType::Interval, 'prescribed_hard_minutes' => $minutes,
        'prescribed_pace_band' => PaceBand::Threshold, 'prescription_race_context' => $context,
    ]);
    $session('2026-08-25', PlanPhase::Peak, 20, ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'on_track']);
    $session('2026-08-27', PlanPhase::Peak, 16, null);
    $session('2026-08-29', PlanPhase::Peak, 35, ['distance_m' => 42_195, 'goal_pace_sec_per_km' => 300, 'kind' => 'marathon', 'band' => 'on_track']);
    $session('2026-08-30', PlanPhase::Peak, 40, ['distance_m' => 21_098, 'goal_pace_sec_per_km' => 300, 'kind' => 'half', 'band' => 'on_track']);
    $session('2026-09-01', PlanPhase::Taper, 12, ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'on_track']);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->lastPeakGoalPaceHardMinutes)->toBe(20);
});

it('carries the longest run so far, the last fast finish and the supported race time the fast finish is sized and paced from', function (): void {
    $user = gathererAthlete();
    PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => Activity::factory()->for($user)->create()->id, 'kind' => 'test', 'distance_m' => 10_000, 'elapsed_time_sec' => 3_000,
        'performed_on' => Carbon::today()->subWeek(), 'confirmed_at' => now(),
    ]);
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-31', 'distance_m' => 10_000, 'goal_time_sec' => 3_000]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => '2026-09-01 07:00', 'distance' => 15_500,
    ]);
    $fastFinish = ['kind' => 'fast_finish', 'race_kind' => '10k', 'distance_m' => 10_000];
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-23', 'session_type' => SessionType::Long, 'prescribed_hard_minutes' => 20, 'prescribed_pace_band' => PaceBand::Threshold, 'prescription_race_context' => $fastFinish]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-30', 'session_type' => SessionType::Long, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'prescription_race_context' => null]);
    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->raceSupportedTimeSec)->toBe(app(RaceAmbitionAssessor::class)->assess($user, $race, Carbon::today())->supportedTimeSec)
        ->and($inputs->raceSupportedTimeSec)->not->toBeNull()
        ->and($inputs->longestRunSoFarKm)->toBe(15.5)
        ->and($inputs->lastFastFinishDate)->toBe('2026-08-23');
});

it('carries the supported 10K time a 5K goal\'s fast finish is paced from', function (): void {
    $user = gathererAthlete();
    PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => Activity::factory()->for($user)->create()->id, 'kind' => 'test', 'distance_m' => 5_000, 'elapsed_time_sec' => 1_400,
        'performed_on' => Carbon::today()->subWeek(), 'confirmed_at' => now(),
    ]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-31', 'distance_m' => 5_000, 'goal_time_sec' => 1_400]);
    $estimate = nonNull(app(VdotEstimator::class)->estimate($user, Carbon::today()));

    expect(nonNull(planInputsGatherer()->forUser($user, Carbon::today())->supportedTenKTimeSec))
        ->toBe((int) round(nonNull(app(VdotEstimator::class)->raceTimeForVdot($estimate['vdot'], 10_000))));
});

it('counts the season\'s longest prescribed long run, sized as the plan sizes it, toward the longest run so far', function (): void {
    $user = gathererAthlete();
    Season::factory()->for($user)->create(['starts_at' => '2026-08-03', 'ends_at' => '2026-10-25']);
    PlannedSession::factory()->for($user)->create(['date' => '2026-07-26', 'session_type' => SessionType::Long, 'volume_multiplier' => 3.0]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-30', 'session_type' => SessionType::Long, 'volume_multiplier' => 1.2]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-31', 'session_type' => SessionType::Easy, 'volume_multiplier' => 3.0]);
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());

    expect(planInputsGatherer()->forUser($user, Carbon::today())->longestRunSoFarKm)
        ->toBe(SegmentGenerator::coreKmFor(SessionType::Long, 0, $baseline['long_run_km'], 1.2, $baseline['long_run_cap_km'], null, $baseline['long_run_progression_cap_km'], easyFloorKm: $baseline['easy_floor_km']))
        ->toBeGreaterThan(0.0);
});

it('counts a graded long run at the size it was graded at, not at the one today\'s higher cap allows', function (): void {
    $user = gathererAthlete();
    Season::factory()->for($user)->create(['starts_at' => '2026-08-03', 'ends_at' => '2026-10-25']);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-30', 'session_type' => SessionType::Long, 'volume_multiplier' => 1.2, 'prescribed_km' => 3.1]);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->longestRunSoFarKm)->toBe(3.1);
});

it('restores the dropped quality session only while this week holds the athlete\'s weekly-drop override', function (?PlanOverrideKind $kind, string $weekStart, bool $restored): void {
    $user = gathererAthlete();
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => $weekStart,
        'reason' => AdaptationReason::RanTooHard,
        'quality_delta' => -1,
        'override_kind' => $kind,
        'override_date' => $kind instanceof PlanOverrideKind ? '2026-09-09' : null,
    ]);

    expect(planInputsGatherer()->forUser($user, Carbon::today())->qualityRestored)->toBe($restored);
})->with([
    'weekly drop this week' => [PlanOverrideKind::WeeklyDrop, '2026-09-07', true],
    'readiness ease this week' => [PlanOverrideKind::ReadinessEase, '2026-09-07', false],
    'no override' => [null, '2026-09-07', false],
    'weekly drop last week' => [PlanOverrideKind::WeeklyDrop, '2026-08-31', false],
]);

it('reads whether the overridden day is still open: today or later, with no run on it yet', function (string $overrideDate, bool $ran, bool $open): void {
    Carbon::setTestNow('2026-09-09 12:00:00');
    $user = gathererAthlete();
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => '2026-09-07',
        'reason' => AdaptationReason::RanTooHard,
        'quality_delta' => -1,
        'override_kind' => PlanOverrideKind::WeeklyDrop,
        'override_date' => $overrideDate,
    ]);
    if ($ran) {
        ActivityDetail::factory()->for(Activity::factory()->for($user))->create(['start_date_local' => Carbon::parse($overrideDate.' 07:00:00'), 'distance' => 8_000]);
    }

    expect(planInputsGatherer()->forUser($user, Carbon::today())->restoredDayOpen)->toBe($open);
})->with([
    'today, not run' => ['2026-09-09', false, true],
    'today, run' => ['2026-09-09', true, false],
    'later this week' => ['2026-09-11', false, true],
    'already past' => ['2026-09-08', false, false],
]);

it('reads whether a budget or hard-day bring-back\'s day is still open', function (PlanOverrideKind $kind, bool $ran, bool $open): void {
    Carbon::setTestNow('2026-09-09 12:00:00');
    $user = gathererAthlete();
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => '2026-09-07',
        'hard_cap_minutes' => 60,
        'override_kind' => $kind,
        'override_date' => '2026-09-09',
    ]);
    if ($ran) {
        ActivityDetail::factory()->for(Activity::factory()->for($user))->create(['start_date_local' => Carbon::parse('2026-09-09 07:00:00'), 'distance' => 8_000]);
    }

    expect(planInputsGatherer()->forUser($user, Carbon::today())->restoredDayOpen)->toBe($open);
})->with([PlanOverrideKind::BudgetDrop, PlanOverrideKind::HardDayDrop])->with([
    'not run' => [false, true],
    'run' => [true, false],
]);

it('reads this week\'s locked hard-minute cap and the day the athlete brought back over it', function (PlanOverrideKind $kind, ?string $overBudget, ?string $overHardDays): void {
    Carbon::setTestNow('2026-09-09 12:00:00');
    $user = gathererAthlete();
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => '2026-09-07',
        'hard_cap_minutes' => 60,
        'override_kind' => $kind,
        'override_date' => '2026-09-12',
    ]);

    $inputs = planInputsGatherer()->forUser($user, Carbon::today());

    expect($inputs->lockedHardCapMinutes)->toBe(60)
        ->and($inputs->budgetOverrideDate)->toBe($overBudget)
        ->and($inputs->hardDayOverrideDate)->toBe($overHardDays);
})->with([
    'budget drop' => [PlanOverrideKind::BudgetDrop, '2026-09-12', null],
    'hard-day drop' => [PlanOverrideKind::HardDayDrop, null, '2026-09-12'],
    'weekly drop' => [PlanOverrideKind::WeeklyDrop, null, null],
]);

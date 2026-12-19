<?php

declare(strict_types=1);

use App\Enums\AdaptationReason;
use App\Enums\FallOffTilt;
use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\PrescriptionReason;
use App\Enums\RaceAmbitionState;
use App\Enums\SegmentKey;
use App\Enums\SessionType;
use App\Services\Run\Plan\GoalPaceWork;
use App\Services\Run\Plan\IntensityPrescription;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanInputs;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TimeTrialSchedule;
use App\Support\Numeric;
use Illuminate\Support\Carbon;

const TRIAL_RACE_DAY = '2026-12-19';

const TRIAL_PACES = ['easy' => 380, 'marathon' => 320, 'threshold' => 295, 'interval' => 270];

/**
 * @param  list<array{date: string, retry: bool, skipped: bool}>  $trials
 */
function trialPlanInputs(
    ?float $raceDistanceM,
    string $today = '2026-10-05',
    ?int $aimSec = 1_400,
    bool $deload = false,
    array $trials = [],
    ?RaceAmbitionState $band = null,
): PlanInputs {
    $raceDate = Carbon::parse(TRIAL_RACE_DAY);
    $goalTimeSec = $raceDistanceM === null ? null : (int) round($raceDistanceM * 0.3);

    return new PlanInputs(
        userId: 1,
        today: Carbon::parse($today),
        seasonStart: $raceDistanceM === null ? Carbon::parse('2026-10-05') : $raceDate->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(19),
        seasonEnd: $raceDistanceM === null ? Carbon::parse('2026-12-27') : $raceDate,
        recovery: null,
        raceDate: $raceDistanceM === null ? null : $raceDate,
        raceDistanceM: $raceDistanceM,
        sessionsPerWeek: 4,
        runDays: null,
        longRunDay: null,
        adaptation: ['reason' => AdaptationReason::Steady, 'deload' => $deload, 'quality_delta' => 0, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
        pinnedDates: [],
        settledDates: [],
        projectedRaceSeconds: $goalTimeSec === null ? null : (float) $goalTimeSec,
        raceGoalTimeSec: $goalTimeSec,
        paces: TRIAL_PACES,
        longRunBaselineKm: 18.0,
        longRunCapKm: 32.0,
        raceAmbitionState: $band,
        raceAmbitionGapPct: $band instanceof RaceAmbitionState ? 0.0 : null,
        timeTrialAimSec: $aimSec,
        timeTrials: $trials,
    );
}

/** The same inputs with every cycle's trial covered by evidence, so no trial is offered. */
function trialFree(PlanInputs $inputs): PlanInputs
{
    return planInputsWith($inputs, ['timeTrialEvidenceDates' => [$inputs->seasonEnd->toDateString()]]);
}

/** A two-run week with no quality slot, no supported time and no paces, opening its season on 2026-10-05. */
function baselineTrialInputs(string $today = '2026-10-05', int $qualityDelta = 0): PlanInputs
{
    return planInputsWith(trialPlanInputs(null, today: $today, aimSec: null), [
        'sessionsPerWeek' => 2,
        'paces' => null,
        'longRunBaselineKm' => 4.0,
        'adaptation' => ['reason' => $qualityDelta < 0 ? AdaptationReason::RanTooHard : AdaptationReason::Steady, 'deload' => false, 'quality_delta' => $qualityDelta, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
    ]);
}

/** @return array<string, array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, fall_off_tilt: FallOffTilt|null, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}> */
function trialPlan(PlanInputs $inputs): array
{
    return app(Periodizer::class)->rowsFor($inputs);
}

/**
 * @param  array<string, array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, fall_off_tilt: FallOffTilt|null, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}>  $rows
 * @return array<string, array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, fall_off_tilt: FallOffTilt|null, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}>
 */
function trialRows(array $rows): array
{
    return array_filter($rows, static fn (array $row): bool => TimeTrial::isTrial($row['prescription_race_context']));
}

/**
 * @param  array<string, array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, fall_off_tilt: FallOffTilt|null, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}>  $rows
 * @return list<string>
 */
function trialWeeksOf(array $rows): array
{
    return array_values(array_unique(array_map(
        static fn (string $date): string => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString(),
        array_keys(trialRows($rows)),
    )));
}

/**
 * Hard days per week: quality sessions with work, and a hard long run.
 *
 * @param  array<string, array{phase: PlanPhase, session_type: SessionType, volume_multiplier: float, fall_off_tilt: FallOffTilt|null, prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null, ...}>  $rows
 * @return array<string, int>
 */
function hardDaysByWeek(array $rows): array
{
    $byWeek = [];
    foreach ($rows as $date => $row) {
        $week = Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();
        $byWeek[$week] ??= 0;
        $byWeek[$week] += $row['prescribed_hard_minutes'] > 0 && $row['session_type'] !== SessionType::Race ? 1 : 0;
    }

    return $byWeek;
}

/**
 * The weeks whose plan holds a Tempo or Interval with work, from the same inputs with no trial at all.
 *
 * @return list<string>
 */
function weeksWithQualitySlot(PlanInputs $inputs): array
{
    $plain = trialPlan(trialFree($inputs));

    return array_values(array_unique(array_map(
        static fn (string $date): string => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString(),
        array_keys(array_filter($plain, static fn (array $row): bool => in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true) && $row['prescribed_hard_minutes'] > 0)),
    )));
}

it('schedules a race season\'s trials counted back from race week, never in its last two weeks', function (): void {
    $rows = trialPlan(trialPlanInputs(10_000.0));

    expect(trialWeeksOf($rows))->toBe(['2026-10-05', '2026-11-09'])
        ->and(array_filter(array_keys(trialRows($rows)), static fn (string $date): bool => $date >= '2026-11-30'))->toBe([]);
});

it('keeps a trial moved off a scheduled deload week in that week\'s cycle once the deload is past', function (): void {
    $inputs = trialPlanInputs(10_000.0, today: '2026-08-31', trials: [['date' => '2026-08-20', 'retry' => false, 'skipped' => true]]);

    expect(TimeTrialSchedule::dueWeeks($inputs))->toContain('2026-08-24')
        ->and(trialPlan(trialPlanInputs(10_000.0, today: '2026-08-17'))['2026-08-24']['phase'])->toBe(PlanPhase::Deload)
        ->and(trialWeeksOf(trialPlan(trialPlanInputs(10_000.0, today: '2026-08-17'))))->toContain('2026-08-17')
        ->and(in_array('2026-08-31', weeksWithQualitySlot($inputs), true))->toBeTrue()
        ->and(trialWeeksOf(trialPlan($inputs)))->not->toContain('2026-08-31');
});

it('moves a trial that a ran-too-hard week left without a quality slot on to three weeks before race week', function (): void {
    $inputs = planInputsWith(trialPlanInputs(10_000.0, today: '2026-11-09'), [
        'adaptation' => ['reason' => AdaptationReason::RanTooHard, 'deload' => false, 'quality_delta' => -1, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
    ]);

    expect(trialWeeksOf(trialPlan($inputs)))->toBe(['2026-11-23']);
});

it('marks the week a ran-too-hard week left without its trial with where the trial moved, or that none is left', function (string $today, ?string $movedTo): void {
    $rows = trialPlan(planInputsWith(trialPlanInputs(10_000.0, today: $today), [
        'adaptation' => ['reason' => AdaptationReason::RanTooHard, 'deload' => false, 'quality_delta' => -1, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
    ]));
    $weekEnd = Carbon::parse($today)->addDays(6)->toDateString();
    $week = array_filter($rows, static fn (string $date): bool => $date <= $weekEnd, ARRAY_FILTER_USE_KEY);

    expect(array_values(array_unique(array_map(static fn (array $row): mixed => $row['deferred_time_trial'] ?? null, $week), SORT_REGULAR)))
        ->toBe([['moved_to' => $movedTo, 'distance_m' => 5_000]]);
})->with([
    'moved past the deload' => ['2026-11-09', '2026-11-23'],
    'the next cycle\'s trial' => ['2026-11-02', '2026-11-09'],
    'no week left' => ['2026-11-23', null],
]);

it('marks no week when every trial lands where it falls due', function (): void {
    expect(array_filter(trialPlan(trialPlanInputs(10_000.0)), static fn (array $row): bool => isset($row['deferred_time_trial'])))->toBe([]);
});

it('runs a 10K trial for a half marathon goal and a 5K one for a 10K goal', function (float $raceDistanceM, int $trialM): void {
    $trials = trialRows(trialPlan(trialPlanInputs($raceDistanceM, aimSec: $trialM === 5_000 ? 1_400 : 2_950)));

    expect($trials)->not->toBeEmpty()
        ->and(array_values(array_unique(array_map(static fn (array $row): int => Numeric::int(data_get($row['prescription_race_context'], 'distance_m')), $trials))))->toBe([$trialM]);
})->with([
    '10K goal' => [10_000.0, 5_000],
    'half goal' => [21_097.5, 10_000],
    'marathon goal' => [42_195.0, 10_000],
]);

it('schedules a season with no race from its third week, then every six', function (): void {
    $rows = trialPlan(trialPlanInputs(null));

    expect(trialWeeksOf($rows))->toBe(['2026-10-19', '2026-11-30'])
        ->and(array_column(trialRows($rows), 'prescription_race_context'))->each->toMatchArray(['distance_m' => 5_000, 'aim_time_sec' => 1_400, 'retry' => 0]);
});

it('puts a 5K baseline trial with no aim in a two-run week with no quality slot on its first easy run, in the season\'s second week', function (): void {
    $rows = trialPlan(baselineTrialInputs());
    $without = trialPlan(trialFree(baselineTrialInputs()));
    $date = nonNull(array_key_first(trialRows($rows)));
    $week = array_filter($without, static fn (string $day): bool => $day >= '2026-10-12' && $day <= '2026-10-18', ARRAY_FILTER_USE_KEY);

    expect(trialWeeksOf($rows)[0])->toBe('2026-10-12')
        ->and($date)->toBe(array_find_key($week, static fn (array $row): bool => $row['session_type'] === SessionType::Easy))
        ->and($rows[$date]['session_type'])->toBe(SessionType::Interval)
        ->and($rows[$date]['prescribed_pace_sec_per_km'])->toBeNull()
        ->and($rows[$date]['prescription_reason'])->toBe(PrescriptionReason::TrialForEasyRun)
        ->and($rows[$date]['prescription_race_context'])->toBe(['kind' => 'time_trial', 'distance_m' => 5_000, 'retry' => 0, 'baseline' => 1])
        ->and(array_column(array_filter($rows, static fn (string $day): bool => $day >= '2026-10-12' && $day <= '2026-10-18', ARRAY_FILTER_USE_KEY), 'session_type'))
        ->toContain(SessionType::Long)
        ->and(array_filter($without, static fn (array $row): bool => in_array($row['session_type'], [SessionType::Tempo, SessionType::Interval], true)))->toBe([]);
});

it('puts an easy-run trial two or more days from every long run, else in place of the long run', function (array $runDays, string $date, int $longRunDay = 6): void {
    $base = count($runDays) === 2 ? baselineTrialInputs() : planInputsWith(trialPlanInputs(10_000.0, today: '2026-08-03', aimSec: null), ['paces' => null, 'seasonStart' => Carbon::parse('2026-08-03')]);
    $rows = trialPlan(planInputsWith($base, ['sessionsPerWeek' => count($runDays), 'runDays' => $runDays, 'longRunDay' => $longRunDay]));
    $longRuns = array_keys(array_filter($rows, static fn (array $row): bool => $row['session_type'] === SessionType::Long));

    expect(array_key_first(trialRows($rows)))->toBe($date);
    foreach (array_keys(trialRows($rows)) as $trialDate) {
        foreach ($longRuns as $longRun) {
            expect(abs(Carbon::parse($trialDate)->diffInDays(Carbon::parse($longRun))))->toBeGreaterThanOrEqual(2.0);
        }
    }
})->with([
    'past the day after last week\'s long run' => [[0, 2, 6], '2026-08-12'],
    'only the day before the long run' => [[5, 6], '2026-10-18'],
    'only the day before next week\'s long run' => [[0, 6], '2026-10-12', 0],
]);

it('gives a two-run athlete with a Saturday long run and a Sunday easy run a 5K baseline in place of the long run, the easy run kept after it', function (): void {
    $rows = trialPlan(planInputsWith(baselineTrialInputs(), ['runDays' => [5, 6], 'longRunDay' => 5]));
    $week = array_filter($rows, static fn (array $row, string $day): bool => $day >= '2026-10-12' && $day <= '2026-10-18' && $row['session_type'] !== SessionType::Rest, ARRAY_FILTER_USE_BOTH);

    expect(array_map(static fn (array $row): string => $row['session_type']->value, $week))->toBe(['2026-10-17' => 'interval', '2026-10-18' => 'easy'])
        ->and($week['2026-10-17']['prescription_race_context'])->toBe(['kind' => 'time_trial', 'distance_m' => 5_000, 'retry' => 0, 'baseline' => 1])
        ->and($week['2026-10-17']['prescription_reason'])->toBe(PrescriptionReason::TrialForLongRun);
});

it('keeps an easy-run trial off the day after last week\'s long run once that run is done', function (): void {
    $inputs = planInputsWith(trialPlanInputs(10_000.0, today: '2026-08-10', aimSec: null), [
        'paces' => null,
        'seasonStart' => Carbon::parse('2026-08-03'),
        'sessionsPerWeek' => 3,
        'runDays' => [0, 2, 6],
        'longRunDay' => 6,
        'actualSessions' => [['date' => '2026-08-09', 'duration_minutes' => 60, 'hard_minutes' => 0.0, 'demanding' => false]],
        'fixedSessions' => ['2026-08-09' => ['session_type' => SessionType::Long, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null]],
    ]);

    expect(array_key_first(trialRows(trialPlan($inputs))))->toBe('2026-08-12');
});

it('records a baseline trial a ran-too-hard week dropped as a baseline trial the athlete can bring back', function (): void {
    $inputs = baselineTrialInputs(today: '2026-10-12', qualityDelta: -1);

    $restorable = nonNull(app(Periodizer::class)->restorableQuality($inputs, trialPlan($inputs)));

    expect($restorable['time_trial'])->toBeTrue()
        ->and($restorable['baseline'] ?? null)->toBeTrue();
});

it('postpones a trial rather than putting it on an easy run when a ran-too-hard week took its quality', function (): void {
    $rows = trialPlan(baselineTrialInputs(today: '2026-10-12', qualityDelta: -1));

    expect(trialWeeksOf($rows)[0])->toBe('2026-10-19')
        ->and(data_get(array_first($rows), 'deferred_time_trial'))->toBe(['moved_to' => '2026-10-19', 'distance_m' => 5_000]);
});

it('places a baseline trial past demanding work with unmeasured hard minutes, and the hard-minute ceiling leaves it whole', function (): void {
    $demanding = ['actualSessions' => [['date' => '2026-10-05', 'duration_minutes' => 40, 'hard_minutes' => null, 'demanding' => true]]];
    $baseline = planInputsWith(trialPlanInputs(null, today: '2026-10-06', aimSec: null), [...$demanding, 'paces' => null, 'seasonStart' => Carbon::parse('2026-09-28')]);
    $aimed = planInputsWith(trialPlanInputs(null, today: '2026-10-06'), [...$demanding, 'seasonStart' => Carbon::parse('2026-09-21')]);
    $week = static fn (array $rows): array => array_filter($rows, static fn (string $day): bool => $day <= '2026-10-11', ARRAY_FILTER_USE_KEY);
    $baselineWeek = $week(trialPlan($baseline));
    $trials = trialRows($baselineWeek);
    $others = array_diff_key($baselineWeek, $trials);

    expect($trials)->toHaveCount(1)
        ->and(nonNull(array_first($trials))['prescribed_hard_minutes'])->toBe(TimeTrial::UNAIMED_HARD_MINUTES)
        ->and(array_filter($others, static fn (array $row): bool => $row['prescribed_hard_minutes'] > 0))->toBe([])
        ->and(TimeTrialSchedule::dueWeeks($aimed)[0])->toBe('2026-10-05')
        ->and(trialRows($week(trialPlan($aimed))))->toBe([]);
});

it('moves a trial due in a deload week to the next week with a quality slot', function (): void {
    $inputs = trialPlanInputs(null, today: '2026-10-19', deload: true);
    $next = array_find(weeksWithQualitySlot($inputs), static fn (string $week): bool => $week > '2026-10-19');

    expect(trialWeeksOf(trialPlan($inputs))[0])->toBe($next)
        ->and(data_get(array_column(trialRows(trialPlan($inputs)), 'prescription_race_context')[0], 'retry'))->toBe(0);
});

it('replaces the week\'s first quality session, so a trial week never gains a hard day', function (?float $raceDistanceM): void {
    $withTrials = trialPlan(trialPlanInputs($raceDistanceM));
    $without = trialPlan(trialFree(trialPlanInputs($raceDistanceM)));

    foreach (trialRows($withTrials) as $date => $row) {
        $week = Carbon::parse($date)->startOfWeek(Carbon::MONDAY);
        $firstQuality = array_find(
            array_keys($without),
            static fn (string $day): bool => $day >= $week->toDateString() && in_array($without[$day]['session_type'], [SessionType::Tempo, SessionType::Interval], true) && $without[$day]['prescribed_hard_minutes'] > 0,
        );
        expect($date)->toBe($firstQuality)
            ->and($row['session_type'])->toBe($without[$date]['session_type']);
    }

    expect(hardDaysByWeek($withTrials))->toBe(hardDaysByWeek($without));
})->with([
    'race season' => [10_000.0],
    'half marathon season' => [21_097.5],
    'no race' => [null],
]);

it('takes a goal-pace week\'s goal-pace session, leaving that week with no goal-pace work', function (): void {
    $rows = trialPlan(trialPlanInputs(10_000.0, band: RaceAmbitionState::OnTrack));
    $goalPaceWeeks = array_values(array_unique(array_map(
        static fn (string $date): string => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString(),
        array_keys(array_filter($rows, static fn (array $row): bool => GoalPaceWork::isGoalPace($row['prescription_race_context']))),
    )));

    expect(GoalPaceWork::inWindow(Carbon::parse('2026-11-09'), Carbon::parse(TRIAL_RACE_DAY), 10_000.0))->toBeTrue()
        ->and(trialWeeksOf($rows))->toContain('2026-11-09')
        ->and($goalPaceWeeks)->not->toContain('2026-11-09')
        ->and($goalPaceWeeks)->toContain('2026-11-23');
});

it('offers a skipped trial once more in the following week\'s first quality slot', function (): void {
    $inputs = trialPlanInputs(null, today: '2026-11-09', trials: [['date' => '2026-11-05', 'retry' => false, 'skipped' => true]]);
    $nextWeekSlot = in_array('2026-11-09', weeksWithQualitySlot($inputs), true);
    $retries = array_filter(trialRows(trialPlan($inputs)), static fn (array $row): bool => data_get($row['prescription_race_context'], 'retry') === 1);

    expect($nextWeekSlot)->toBeTrue()
        ->and(array_map(static fn (string $date): string => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString(), array_keys($retries)))
        ->toBe(['2026-11-09']);
});

/**
 * @return array{string, list<array{date: string, retry: bool, skipped: bool}>}
 */
function noRetryTrialCase(string $case): array
{
    return match ($case) {
        'run' => ['2026-11-09', [['date' => '2026-11-05', 'retry' => false, 'skipped' => false]]],
        'retry skipped' => ['2026-11-16', [['date' => '2026-11-05', 'retry' => false, 'skipped' => true], ['date' => '2026-11-12', 'retry' => true, 'skipped' => true]]],
        'deload the week after' => ['2026-10-26', [['date' => '2026-10-22', 'retry' => false, 'skipped' => true]]],
        default => throw new InvalidArgumentException("Unknown trial case {$case}."),
    };
}

it('offers no retry for a trial that was run, a skipped retry, or a following deload week', function (string $case): void {
    [$today, $trials] = noRetryTrialCase($case);
    $rows = trialPlan(trialPlanInputs(null, today: $today, trials: $trials));

    expect(array_filter(trialRows($rows), static fn (array $row, string $date): bool => $date < '2026-11-30', ARRAY_FILTER_USE_BOTH))->toBe([]);
})->with([
    'run' => ['run'],
    'retry skipped' => ['retry skipped'],
    'deload the week after' => ['deload the week after'],
]);

it('writes the trial day as the trial distance alone, at the aim', function (): void {
    $date = nonNull(array_key_first(trialRows(trialPlan(trialPlanInputs(null)))));
    $row = trialPlan(trialPlanInputs(null))[$date];
    $segments = SegmentGenerator::forPrescription(
        $row['session_type'],
        $row['phase'],
        TimeTrial::dayKm($row['session_type'], $row['prescription_race_context']) ?? 0.0,
        TRIAL_PACES,
        new IntensityPrescription($row['prescribed_hard_minutes'], $row['prescribed_pace_band'], $row['prescribed_pace_sec_per_km'], null, $row['prescription_race_context']),
    );

    expect($row['prescribed_pace_band'])->toBe(PaceBand::Interval)
        ->and($row['prescribed_pace_sec_per_km'])->toBe(280)
        ->and($row['fall_off_tilt'])->toBeNull()
        ->and(array_map(static fn ($segment): string => $segment->key->value, $segments))->toBe([SegmentKey::Main->value])
        ->and($segments[0]->km)->toBe(5.0)
        ->and($segments[0]->paceSecPerKm)->toBe(280);
});

it('records a time trial a ran-too-hard week dropped as a time trial the athlete can bring back', function (): void {
    $inputs = planInputsWith(trialPlanInputs(10_000.0, today: '2026-11-09'), [
        'adaptation' => ['reason' => AdaptationReason::RanTooHard, 'deload' => false, 'quality_delta' => -1, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
    ]);

    $restorable = nonNull(app(Periodizer::class)->restorableQuality($inputs, trialPlan($inputs)));

    expect($restorable['time_trial'])->toBeTrue()
        ->and(TimeTrial::isTrial(trialPlan($inputs->withQualityRestored(true))[$restorable['date']]['prescription_race_context']))->toBeTrue();
});

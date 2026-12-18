<?php

declare(strict_types=1);

use App\Enums\PaceBand;
use App\Enums\PrescriptionReason;
use App\Enums\SessionType;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Support\Carbon;

const TRIAL_ZONES = ['Z1' => ['lo' => 116, 'hi' => 138], 'Z2' => ['lo' => 138, 'hi' => 154], 'Z3' => ['lo' => 154, 'hi' => 168], 'Z4' => ['lo' => 168, 'hi' => 176], 'Z5' => ['lo' => 176, 'hi' => 999]];

/** @param  array<string, int|float|string>|null  $context */
function contextIsTrial(?array $context): bool
{
    return TimeTrial::isTrial($context);
}

it('runs a 10K for a half marathon or longer goal once the single-run cap holds it, and a 5K otherwise', function (?float $raceDistanceM, float $singleRunCapKm, int $trialM): void {
    expect(TimeTrial::distanceFor($raceDistanceM, $singleRunCapKm))->toBe($trialM);
})->with([
    'no race' => [null, INF, 5_000],
    '5K' => [5_000.0, INF, 5_000],
    '10K' => [10_000.0, INF, 5_000],
    '15K' => [15_000.0, INF, 10_000],
    'half' => [21_097.5, INF, 10_000],
    'marathon' => [42_195.0, INF, 10_000],
    'ultra' => [50_000.0, INF, 10_000],
    'half, cap just under 10 km' => [21_097.5, 9.9, 5_000],
    'half, cap at 10 km' => [21_097.5, 10.0, 10_000],
    'marathon, cap of a 4 km longest run' => [42_195.0, 4.4, 5_000],
]);

it('prescribes the trial at the aim, as hard work carrying its own context', function (): void {
    $prescription = new TimeTrial(5_000, 1_500, retry: true)->prescription();

    expect($prescription->hardMinutes)->toBe(25)
        ->and($prescription->paceBand)->toBe(PaceBand::Interval)
        ->and($prescription->paceSecPerKm)->toBe(300)
        ->and($prescription->raceContext)->toBe(['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 1])
        ->and(TimeTrial::isTrial($prescription->raceContext))->toBeTrue()
        ->and(new TimeTrial(10_000, 3_100)->prescription()->paceBand)->toBe(PaceBand::Threshold)
        ->and(contextIsTrial(['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'on_track']))->toBeFalse()
        ->and(contextIsTrial(null))->toBeFalse();
});

it('sizes a trial day as the trial distance alone, and no other day', function (): void {
    $context = new TimeTrial(10_000, 3_100)->context();

    expect(TimeTrial::dayKm(SessionType::Tempo, $context))->toBe(10.0)
        ->and(TimeTrial::dayKm(SessionType::Interval, new TimeTrial(5_000, 1_500)->context()))->toBe(5.0)
        ->and(TimeTrial::dayKm(SessionType::Easy, $context))->toBeNull()
        ->and(TimeTrial::dayKm(SessionType::Tempo, null))->toBeNull();
});

it('reads a stored trial back only while it is still hard work on a quality day', function (array $attributes, bool $isTrial): void {
    $session = new PlannedSession()->forceFill([
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => new TimeTrial(5_000, 1_500)->context(),
        ...$attributes,
    ]);

    expect(TimeTrial::of($session) instanceof TimeTrial)->toBe($isTrial);
})->with([
    'as written' => [[], true],
    'kept easy' => [['prescribed_hard_minutes' => 0], false],
    'turned easy' => [['session_type' => SessionType::Easy], false],
    'another quality day' => [['prescription_race_context' => null], false],
]);

it('counts a run that reaches the trial distance and the aim, or the effort zone', function (float $meters, ?float $seconds, ?float $heartRate, ?string $basis): void {
    expect(new TimeTrial(5_000, 1_500)->gate($meters, $seconds, $heartRate, TRIAL_ZONES))->toBe($basis);
})->with([
    'on the aim' => [5_000.0, 1_500.0, null, 'pace'],
    'inside the slack' => [5_000.0, 1_575.0, null, 'pace'],
    'past the slack' => [5_000.0, 1_576.0, null, null],
    'a long run scaled to the trial' => [5_400.0, 1_700.0, null, 'pace'],
    'slow but in zone 4' => [5_000.0, 1_800.0, 168.0, 'heart_rate'],
    'slow below zone 4' => [5_000.0, 1_800.0, 167.0, null],
    'slow with no heart rate' => [5_000.0, 1_800.0, null, null],
    'too short however fast' => [4_400.0, 1_200.0, 180.0, null],
    'too long however fast' => [5_600.0, 1_500.0, 180.0, null],
    'no distance' => [0.0, 1_500.0, 180.0, null],
]);

it('prescribes a trial with no aim as hard work with no pace, as an interval day', function (): void {
    $trial = new TimeTrial(5_000, null);
    $prescription = $trial->prescription();

    expect($prescription->paceSecPerKm)->toBeNull()
        ->and($prescription->paceBand)->toBe(PaceBand::Interval)
        ->and($prescription->hardMinutes)->toBe(TimeTrial::UNAIMED_HARD_MINUTES)
        ->and($prescription->isEasy())->toBeFalse()
        ->and($prescription->raceContext)->toBe(['kind' => 'time_trial', 'distance_m' => 5_000, 'retry' => 0])
        ->and($trial->sessionType())->toBe(SessionType::Interval)
        ->and($prescription->reason)->toBe(PrescriptionReason::TrialForQuality)
        ->and($trial->prescription(SessionType::Easy)->reason)->toBe(PrescriptionReason::TrialForEasyRun)
        ->and($trial->prescription(SessionType::Long)->reason)->toBe(PrescriptionReason::TrialForLongRun)
        ->and(new TimeTrial(10_000, null)->sessionType())->toBe(SessionType::Tempo);
});

it('stores and reads back a baseline trial\'s mark', function (): void {
    $session = new PlannedSession()->forceFill([
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => TimeTrial::UNAIMED_HARD_MINUTES,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => null,
        'prescription_race_context' => new TimeTrial(5_000, null, baseline: true)->context(),
    ]);

    expect(new TimeTrial(5_000, null, baseline: true)->context())->toBe(['kind' => 'time_trial', 'distance_m' => 5_000, 'retry' => 0, 'baseline' => 1])
        ->and(TimeTrial::of($session)?->baseline)->toBeTrue();
});

it('reads a stored trial with no aim back with no aim', function (): void {
    $session = new PlannedSession()->forceFill([
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => TimeTrial::UNAIMED_HARD_MINUTES,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => null,
        'prescription_race_context' => new TimeTrial(5_000, null)->context(),
    ]);

    expect(TimeTrial::of($session)?->aimTimeSec)->toBeNull()
        ->and(TimeTrial::of($session)?->distanceM)->toBe(5_000);
});

it('counts a run on a trial with no aim only by the effort zone, leaving any other run to the ask', function (float $meters, ?float $seconds, ?float $heartRate, ?string $basis): void {
    expect(new TimeTrial(5_000, null)->gate($meters, $seconds, $heartRate, TRIAL_ZONES))->toBe($basis);
})->with([
    'in zone 4' => [5_000.0, 1_800.0, 168.0, 'heart_rate'],
    'fast but below zone 4' => [5_000.0, 1_100.0, 167.0, null],
    'fast with no heart rate' => [5_000.0, 1_100.0, null, null],
    'in zone 4 but too short' => [4_400.0, 1_500.0, 180.0, null],
]);

it('reads a trial as skipped when excused, not run, or eased to easy or rest', function (array $attributes, bool $ran, bool $skipped): void {
    $session = new PlannedSession()->forceFill([
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescription_race_context' => new TimeTrial(5_000, 1_500)->context(),
        'skipped' => false,
        ...$attributes,
    ]);

    expect(TimeTrial::countsAsSkipped($session, $ran))->toBe($skipped);
})->with([
    'run as planned' => [[], true, false],
    'excused' => [['skipped' => true], true, true],
    'nothing run' => [[], false, true],
    'eased to easy' => [['clamped_km' => 6.0], true, true],
    'shown rest when run' => [['intent_evidence' => ['effective_type' => 'rest']], true, true],
    'shown easy when run' => [['intent_evidence' => ['effective_type' => 'easy']], true, true],
]);

/** @return list<array<string, int|string>> */
function trialSplits(?int $heartRate = 172): array
{
    return [
        ['km' => 1, 'pace' => '6:40', 'elapsed_sec' => 400, 'distance_m' => 1000],
        ['km' => 2, 'pace' => '6:40', 'elapsed_sec' => 400, 'distance_m' => 1000],
        ...array_map(static fn (int $km): array => ['km' => $km, 'pace' => '4:50', 'elapsed_sec' => 290, 'distance_m' => 1000, ...($heartRate === null ? [] : ['avg_hr' => $heartRate])], range(3, 7)),
    ];
}

it('reads a run longer than the band by its fastest split at the trial distance, never the whole run', function (?int $splitHeartRate, ?float $runHeartRate, ?float $heartRate, ?string $heartRateSource): void {
    $run = new ActivityDetail(['distance' => 7_000.0, 'elapsed_time' => 2_250, 'average_heartrate' => $runHeartRate, 'stream_summary' => ['per_km' => trialSplits($splitHeartRate)]]);
    $trial = new TimeTrial(5_000, 1_500);
    $reading = $trial->reading($run);

    expect($reading)->toEqual(['distance_m' => 5_000.0, 'time_sec' => 1_450.0, 'heart_rate' => $heartRate, 'source' => 'split', 'heart_rate_source' => $heartRateSource])
        ->and($trial->passes($reading, TRIAL_ZONES))->toBe('pace');
})->with([
    'split heart rate' => [172, 150.0, 172.0, 'split'],
    'the whole run\'s heart rate when the split has none' => [null, 150.0, 150.0, 'run'],
    'no heart rate at all' => [null, null, null, null],
]);

it('reads the whole run when it is inside the band, shorter than it, or has no split at the trial distance', function (float $meters, ?array $summary): void {
    $run = new ActivityDetail(['distance' => $meters, 'elapsed_time' => 1_800, 'average_heartrate' => 160.0, 'stream_summary' => $summary]);

    expect(new TimeTrial(5_000, 1_500)->reading($run))->toEqual(['distance_m' => $meters, 'time_sec' => 1_800.0, 'heart_rate' => 160.0, 'source' => 'run', 'heart_rate_source' => 'run']);
})->with([
    'inside the band' => [5_100.0, ['per_km' => trialSplits()]],
    'shorter than the band' => [4_000.0, null],
    'longer with no splits' => [7_000.0, null],
]);

it('says how long a deferred trial waits, or that it comes off the plan', function (?string $movedTo, int $distanceM, string $note): void {
    expect(TimeTrial::deferralNote(['distance_m' => $distanceM, 'moved_to' => $movedTo], Carbon::parse('2026-11-09')))->toBe($note);
})->with([
    'a week' => ['2026-11-16', 5_000, "this week's 5k time trial waits a week."],
    'two weeks' => ['2026-11-23', 10_000, "this week's 10k time trial waits 2 weeks."],
    'none left' => [null, 5_000, "this week's 5k time trial comes off the plan, there's no week left to fit it."],
]);

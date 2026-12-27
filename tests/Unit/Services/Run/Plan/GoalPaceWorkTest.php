<?php

declare(strict_types=1);

use App\Enums\AdaptationReason;
use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\RaceAmbitionState;
use App\Enums\SessionType;
use App\Services\Run\Plan\GoalPaceWork;
use App\Services\Run\Plan\PlanInputs;
use Illuminate\Support\Carbon;

function goalPaceWorkInputs(float $distanceM, ?RaceAmbitionState $band, ?int $goalTimeSec = 3000, ?int $steppingStonePace = null): PlanInputs
{
    return new PlanInputs(
        userId: 1,
        today: Carbon::parse('2026-11-02'),
        seasonStart: Carbon::parse('2026-08-03'),
        seasonEnd: Carbon::parse('2026-12-19'),
        recovery: null,
        raceDate: Carbon::parse('2026-12-19'),
        raceDistanceM: $distanceM,
        sessionsPerWeek: 4,
        runDays: null,
        longRunDay: null,
        adaptation: ['reason' => AdaptationReason::Steady, 'deload' => false, 'quality_delta' => 0, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
        pinnedDates: [],
        settledDates: [],
        projectedRaceSeconds: null,
        raceGoalTimeSec: $goalTimeSec,
        raceAmbitionState: $band,
        raceSteppingStonePaceSecPerKm: $steppingStonePace,
    );
}

it('counts the window back from race week, inclusive', function (string $monday, float $distanceM, bool $inside): void {
    expect(GoalPaceWork::inWindow(Carbon::parse($monday), Carbon::parse('2026-12-19'), $distanceM))->toBe($inside);
})->with([
    '10K race week' => ['2026-12-14', 10_000.0, true],
    '10K week 6' => ['2026-11-09', 10_000.0, true],
    '10K week 7' => ['2026-11-02', 10_000.0, false],
    'half week 8' => ['2026-10-26', 21_097.5, true],
    'half week 9' => ['2026-10-19', 21_097.5, false],
    'after race week' => ['2026-12-21', 21_097.5, false],
]);

it('sizes the window and kind by race distance', function (float $distanceM, int $weeks, string $kind): void {
    expect(GoalPaceWork::windowWeeks($distanceM))->toBe($weeks)
        ->and(GoalPaceWork::kindFor($distanceM))->toBe($kind);
})->with([
    [3_000.0, 6, '5k'],
    [5_000.0, 6, '5k'],
    [10_000.0, 6, '10k'],
    [15_000.0, 8, 'half'],
    [21_097.5, 8, 'half'],
    [42_195.0, 8, 'marathon'],
]);

it('exists only for supported bands, race phases and dedicated preparation inside the window', function (float $distanceM, ?RaceAmbitionState $band, PlanPhase $phase, string $monday, ?int $goalTimeSec, bool $exists): void {
    expect(GoalPaceWork::forWeek(goalPaceWorkInputs($distanceM, $band, $goalTimeSec), Carbon::parse($monday), $phase) instanceof GoalPaceWork)->toBe($exists);
})->with([
    'on track' => [10_000.0, RaceAmbitionState::OnTrack, PlanPhase::Peak, '2026-11-16', 3000, true],
    'ambitious without a stepping stone' => [10_000.0, RaceAmbitionState::Ambitious, PlanPhase::Taper, '2026-12-14', 3000, false],
    'unsupported without a stepping stone' => [10_000.0, RaceAmbitionState::Unsupported, PlanPhase::Peak, '2026-11-16', 3000, false],
    'low evidence' => [10_000.0, RaceAmbitionState::LowEvidence, PlanPhase::Peak, '2026-11-16', 3000, false],
    'unknown' => [10_000.0, RaceAmbitionState::Unknown, PlanPhase::Peak, '2026-11-16', 3000, false],
    'no band' => [10_000.0, null, PlanPhase::Peak, '2026-11-16', 3000, false],
    'deload' => [10_000.0, RaceAmbitionState::OnTrack, PlanPhase::Deload, '2026-11-16', 3000, false],
    'base' => [10_000.0, RaceAmbitionState::OnTrack, PlanPhase::Base, '2026-11-16', 3000, false],
    'outside the window' => [10_000.0, RaceAmbitionState::OnTrack, PlanPhase::Build, '2026-11-02', 3000, false],
    'ultra' => [50_000.0, RaceAmbitionState::OnTrack, PlanPhase::Peak, '2026-11-16', 3000, false],
    'no goal time' => [10_000.0, RaceAmbitionState::OnTrack, PlanPhase::Peak, '2026-11-16', null, false],
]);

it('carries the goal pace, kind and band it was generated with', function (): void {
    $work = GoalPaceWork::forWeek(goalPaceWorkInputs(10_000.0, RaceAmbitionState::OnTrack), Carbon::parse('2026-11-16'), PlanPhase::Peak);

    expect($work?->context())->toBe(['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'on_track'])
        ->and($work?->paceBand())->toBe(PaceBand::Threshold)
        ->and($work?->isMarathon())->toBeFalse()
        ->and($work?->racesLongAtGoalPace())->toBeFalse();
});

it('runs an unsupported goal at its stepping-stone pace, never the goal or the supported pace', function (): void {
    $work = GoalPaceWork::forWeek(goalPaceWorkInputs(10_000.0, RaceAmbitionState::Unsupported, 3200, 310), Carbon::parse('2026-11-16'), PlanPhase::Peak);

    expect($work?->context())->toBe(['distance_m' => 10_000, 'goal_pace_sec_per_km' => 310, 'kind' => '10k', 'band' => 'unsupported'])
        ->and(GoalPaceWork::isSteppingStone($work?->context()))->toBeTrue();
});

it('runs an ambitious goal at its stepping-stone pace with the real goal pace for the final work unit', function (): void {
    $work = GoalPaceWork::forWeek(goalPaceWorkInputs(10_000.0, RaceAmbitionState::Ambitious, 3000, 310), Carbon::parse('2026-11-16'), PlanPhase::Peak);

    expect($work?->context())->toBe(['distance_m' => 10_000, 'goal_pace_sec_per_km' => 310, 'kind' => '10k', 'band' => 'ambitious', 'final_pace_sec_per_km' => 300])
        ->and(GoalPaceWork::isSteppingStone($work?->context()))->toBeTrue()
        ->and(GoalPaceWork::finalPaceOf($work?->context()))->toBe(300);
});

it('runs an ambitious goal wholly at goal pace once its stepping-stone pace reaches it', function (): void {
    $work = GoalPaceWork::forWeek(goalPaceWorkInputs(10_000.0, RaceAmbitionState::Ambitious, 3000, 300), Carbon::parse('2026-11-16'), PlanPhase::Peak);

    expect($work?->context())->toBe(['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'ambitious'])
        ->and(GoalPaceWork::isSteppingStone($work?->context()))->toBeFalse();
});

it('carries the peak rep length into taper reps, and only there', function (float $distanceM, PlanPhase $phase, string $monday, ?int $repMinutes): void {
    $work = GoalPaceWork::forWeek(goalPaceWorkInputs($distanceM, RaceAmbitionState::OnTrack), Carbon::parse($monday), $phase);

    expect($work?->context()['rep_minutes'] ?? null)->toBe($repMinutes)
        ->and(GoalPaceWork::repMinutesOf($work?->context()))->toBe($repMinutes);
})->with([
    '10K taper' => [10_000.0, PlanPhase::Taper, '2026-12-07', 4],
    '10K peak' => [10_000.0, PlanPhase::Peak, '2026-11-16', null],
    'half taper block' => [21_097.5, PlanPhase::Taper, '2026-12-07', null],
]);

it('names stepping-stone work by the band and final pace it was generated with', function (?array $context, bool $steppingStone): void {
    expect(GoalPaceWork::isSteppingStone($context))->toBe($steppingStone);
})->with([
    'unsupported' => [['kind' => '10k', 'band' => 'unsupported'], true],
    'on track' => [['kind' => '10k', 'band' => 'on_track'], false],
    'ambitious with a goal-pace final unit' => [['kind' => 'half', 'band' => 'ambitious', 'final_pace_sec_per_km' => 299], true],
    'ambitious generated before the final unit' => [['kind' => 'half', 'band' => 'ambitious'], false],
    'supported marathon tempo' => [['kind' => 'marathon'], false],
    'no context' => [null, false],
]);

it('picks a pace band per kind and races the long run at goal pace only for an on-track or stepping-stone marathon', function (string $kind, RaceAmbitionState $band, PaceBand $paceBand, bool $long): void {
    $work = new GoalPaceWork($kind, 1, 300, $band);

    expect($work->paceBand())->toBe($paceBand)
        ->and($work->racesLongAtGoalPace())->toBe($long);
})->with([
    ['5k', RaceAmbitionState::OnTrack, PaceBand::Interval, false],
    ['half', RaceAmbitionState::OnTrack, PaceBand::Threshold, false],
    ['marathon', RaceAmbitionState::OnTrack, PaceBand::Marathon, true],
    ['marathon', RaceAmbitionState::Ambitious, PaceBand::Marathon, false],
    ['marathon', RaceAmbitionState::Unsupported, PaceBand::Marathon, true],
    ['half', RaceAmbitionState::Unsupported, PaceBand::Threshold, false],
]);

it('replaces the kind\'s own form first, otherwise the week\'s first tempo or interval', function (string $kind, array $types, ?string $replaced): void {
    $rows = [];
    foreach ($types as $date => $type) {
        $rows[$date] = ['session_type' => $type];
    }

    expect(new GoalPaceWork($kind, 1, 300, RaceAmbitionState::OnTrack)->replacedDate($rows))->toBe($replaced);
})->with([
    '10K prefers the interval' => ['10k', ['2026-11-19' => SessionType::Interval, '2026-11-17' => SessionType::Tempo, '2026-11-22' => SessionType::Long], '2026-11-19'],
    '10K falls back to the tempo' => ['10k', ['2026-11-19' => SessionType::Tempo, '2026-11-22' => SessionType::Long], '2026-11-19'],
    'half prefers the tempo' => ['half', ['2026-11-17' => SessionType::Interval, '2026-11-19' => SessionType::Tempo], '2026-11-19'],
    'half takes the first interval' => ['half', ['2026-11-19' => SessionType::Interval, '2026-11-17' => SessionType::Interval], '2026-11-17'],
    'no quality' => ['5k', ['2026-11-22' => SessionType::Long, '2026-11-18' => SessionType::Easy], null],
]);

it('shapes goal-pace work by kind and leaves every other session its own shape', function (SessionType $type, ?array $context, SessionType $shape): void {
    expect(GoalPaceWork::shapeOf($type, $context))->toBe($shape);
})->with([
    'reps on a 10K tempo day' => [SessionType::Tempo, ['kind' => '10k', 'band' => 'on_track'], SessionType::Interval],
    'a block on a half interval day' => [SessionType::Interval, ['kind' => 'half', 'band' => 'ambitious'], SessionType::Tempo],
    'a marathon long run' => [SessionType::Long, ['kind' => 'marathon', 'band' => 'on_track'], SessionType::Long],
    'supported marathon tempo' => [SessionType::Tempo, ['kind' => 'marathon'], SessionType::Tempo],
    'no context' => [SessionType::Interval, null, SessionType::Interval],
]);

it('leaves a goal far slower than supported fitness without goal-pace work', function (?float $gapPct, bool $exists): void {
    $inputs = goalPaceWorkInputs(10_000.0, RaceAmbitionState::OnTrack);
    $inputs = planInputsWith($inputs, ['raceAmbitionGapPct' => $gapPct]);

    expect(GoalPaceWork::forWeek($inputs, Carbon::parse('2026-11-16'), PlanPhase::Peak) instanceof GoalPaceWork)->toBe($exists);
})->with([
    'faster than supported' => [2.0, true],
    'at the slower edge of on track' => [-3.0, true],
    'far slower than supported' => [-20.0, false],
    'no gap' => [null, true],
]);

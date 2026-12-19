<?php

declare(strict_types=1);

use App\Services\Run\Plan\TimeTrial;
use App\Enums\AdaptationReason;
use App\Enums\PlanPhase;
use App\Services\Run\Plan\PlanInputs;
use App\Services\Run\Plan\TimeTrialSchedule;
use Illuminate\Support\Carbon;

/**
 * Race on Saturday 2026-12-19, race week from 2026-12-14; the season starts on 2026-08-03.
 *
 * @param  list<array{date: string, retry: bool, skipped: bool}>  $trials
 * @param  list<string>  $evidence
 */
function trialScheduleInputs(bool $race = true, array $trials = [], array $evidence = [], ?int $aim = 1_500, int $sessions = 4, bool $twoRunQuality = false, float $raceDistanceM = 10_000.0, string $raceDay = '2026-12-19', float $singleRunCapKm = INF): PlanInputs
{
    return new PlanInputs(
        userId: 1,
        today: Carbon::parse('2026-08-03'),
        seasonStart: Carbon::parse('2026-08-03'),
        seasonEnd: Carbon::parse($race ? $raceDay : '2026-10-25'),
        recovery: null,
        raceDate: $race ? Carbon::parse($raceDay) : null,
        raceDistanceM: $race ? $raceDistanceM : null,
        sessionsPerWeek: $sessions,
        runDays: null,
        longRunDay: null,
        adaptation: ['reason' => AdaptationReason::Steady, 'deload' => false, 'quality_delta' => 0, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
        pinnedDates: [],
        settledDates: [],
        projectedRaceSeconds: null,
        longRunProgressionCapKm: $singleRunCapKm,
        twoRunQualityEligible: $twoRunQuality,
        timeTrialAimSec: $aim,
        timeTrials: $trials,
        timeTrialEvidenceDates: $evidence,
    );
}

/**
 * @param  list<string>  $weeks
 * @param  list<string>  $deloads
 * @return array<string, 'none'|'trial'|'retry'> week start => what is offered there, in order
 */
function offeredWeeks(TimeTrialSchedule $schedule, array $weeks, array $deloads = []): array
{
    $offered = [];
    foreach ($weeks as $week) {
        $trial = $schedule->forWeek(Carbon::parse($week), in_array($week, $deloads, true) ? PlanPhase::Deload : PlanPhase::Build);
        $offered[$week] = $trial instanceof TimeTrial ? $trial->retry ? 'retry' : 'trial' : ('none');
        if ($trial instanceof TimeTrial) {
            $schedule->placedIn(Carbon::parse($week), $trial->baseline);
        }
    }

    return $offered;
}

it('counts a race season back from race week, the last four weeks out, then every six', function (): void {
    expect(TimeTrialSchedule::dueWeeks(trialScheduleInputs()))->toBe(['2026-08-24', '2026-10-05', '2026-11-16']);
});

it('counts a season with no race forward from its third week, then every six', function (): void {
    expect(TimeTrialSchedule::dueWeeks(trialScheduleInputs(race: false)))->toBe(['2026-08-17', '2026-09-28']);
});

it('offers a retry three weeks before the race, and never a trial in the last two', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-11-17', 'retry' => false, 'skipped' => true]]));
    $late = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-11-24', 'retry' => false, 'skipped' => true]]));

    expect(offeredWeeks($schedule, ['2026-11-23', '2026-11-30', '2026-12-07', '2026-12-14']))
        ->toBe(['2026-11-23' => 'retry', '2026-11-30' => 'none', '2026-12-07' => 'none', '2026-12-14' => 'none'])
        ->and(offeredWeeks($late, ['2026-11-30', '2026-12-07', '2026-12-14']))
        ->toBe(['2026-11-30' => 'none', '2026-12-07' => 'none', '2026-12-14' => 'none']);
});

it('moves a trial whose due week could not hold it on to three weeks before the race', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs());
    $schedule->forWeek(Carbon::parse('2026-11-16'), PlanPhase::Build);

    expect($schedule->forWeek(Carbon::parse('2026-11-23'), PlanPhase::Build)?->retry)->toBeFalse()
        ->and($schedule->forWeek(Carbon::parse('2026-11-30'), PlanPhase::Build))->toBeNull();
});

it('offers one trial per cycle, in its due week', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs());

    expect(offeredWeeks($schedule, ['2026-08-17', '2026-08-24', '2026-08-31', '2026-09-28', '2026-10-05', '2026-10-12']))
        ->toBe(['2026-08-17' => 'none', '2026-08-24' => 'trial', '2026-08-31' => 'none', '2026-09-28' => 'none', '2026-10-05' => 'trial', '2026-10-12' => 'none']);
});

it('moves a trial due in a scheduled deload week to the week before it', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(), deloadWeeks: ['2026-11-16']);

    expect(offeredWeeks($schedule, ['2026-11-09', '2026-11-16', '2026-11-23'], deloads: ['2026-11-16']))
        ->toBe(['2026-11-09' => 'trial', '2026-11-16' => 'none', '2026-11-23' => 'none']);
});

it('moves a deload-week trial on to the next week when the week before it is refused too', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(), deloadWeeks: ['2026-08-24']);

    expect(offeredWeeks($schedule, ['2026-08-17', '2026-08-24', '2026-08-31'], deloads: ['2026-08-17', '2026-08-24']))
        ->toBe(['2026-08-17' => 'none', '2026-08-24' => 'none', '2026-08-31' => 'trial']);
});

it('moves a trial due in a deload week to the next week of its cycle, without spending the retry', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs());

    expect(offeredWeeks($schedule, ['2026-08-24', '2026-08-31', '2026-09-07'], deloads: ['2026-08-24']))
        ->toBe(['2026-08-24' => 'none', '2026-08-31' => 'trial', '2026-09-07' => 'none']);
});

it('keeps a trial pending through a week that could not hold it', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs());

    expect($schedule->forWeek(Carbon::parse('2026-08-24'), PlanPhase::Build)?->retry)->toBeFalse()
        ->and($schedule->forWeek(Carbon::parse('2026-08-31'), PlanPhase::Build)?->retry)->toBeFalse();
});

it('skips a trial when evidence at its distance landed in the four weeks before it', function (string $evidenceOn, string $offered): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(evidence: [$evidenceOn]));

    expect(offeredWeeks($schedule, ['2026-08-24', '2026-08-31']))->toHaveKey('2026-08-24', $offered);
})->with([
    'three weeks before' => ['2026-08-03', 'none'],
    'exactly four weeks before' => ['2026-07-27', 'none'],
    'more than four weeks before' => ['2026-07-26', 'trial'],
]);

it('keeps a skip for evidence through the rest of its cycle', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(evidence: ['2026-08-05']));

    expect(offeredWeeks($schedule, ['2026-08-24', '2026-08-31', '2026-09-07']))
        ->toBe(['2026-08-24' => 'none', '2026-08-31' => 'none', '2026-09-07' => 'none']);
});

it('offers a skipped trial once more the following week, and never a second time', function (): void {
    $skipped = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-08-25', 'retry' => false, 'skipped' => true]]));
    $retrySkipped = new TimeTrialSchedule(trialScheduleInputs(trials: [
        ['date' => '2026-08-25', 'retry' => false, 'skipped' => true],
        ['date' => '2026-09-01', 'retry' => true, 'skipped' => true],
    ]));
    $run = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-08-25', 'retry' => false, 'skipped' => false]]));

    expect(offeredWeeks($skipped, ['2026-08-31', '2026-09-07']))->toBe(['2026-08-31' => 'retry', '2026-09-07' => 'none'])
        ->and(offeredWeeks($retrySkipped, ['2026-09-07', '2026-09-14']))->toBe(['2026-09-07' => 'none', '2026-09-14' => 'none'])
        ->and(offeredWeeks($run, ['2026-08-31']))->toBe(['2026-08-31' => 'none']);
});

it('drops the retry when the following week is a deload, inside the last two weeks, or covered by fresh evidence', function (PlanInputs $inputs, string $week, bool $deload): void {
    expect(new TimeTrialSchedule($inputs)->forWeek(Carbon::parse($week), $deload ? PlanPhase::Deload : PlanPhase::Build))->toBeNull();
})->with([
    'deload' => [fn (): PlanInputs => trialScheduleInputs(trials: [['date' => '2026-08-25', 'retry' => false, 'skipped' => true]]), '2026-08-31', true],
    'last two weeks' => [fn (): PlanInputs => trialScheduleInputs(trials: [['date' => '2026-11-24', 'retry' => false, 'skipped' => true]]), '2026-11-30', false],
    'fresh evidence' => [fn (): PlanInputs => trialScheduleInputs(trials: [['date' => '2026-08-25', 'retry' => false, 'skipped' => true]], evidence: ['2026-08-27']), '2026-08-31', false],
]);

it('opens a season with no supported time or no quality slot with a baseline trial in its second week, the cadence following it', function (PlanInputs $inputs, array $due): void {
    expect(TimeTrialSchedule::dueWeeks($inputs))->toBe($due);
})->with([
    'race, no supported time' => [fn (): PlanInputs => trialScheduleInputs(aim: null), ['2026-08-10', '2026-10-05', '2026-11-16']],
    'no race, no supported time' => [fn (): PlanInputs => trialScheduleInputs(race: false, aim: null), ['2026-08-10', '2026-09-21']],
    'race, two runs with no quality slot' => [fn (): PlanInputs => trialScheduleInputs(sessions: 2), ['2026-08-10', '2026-10-05', '2026-11-16']],
    'no race, two runs with no quality slot' => [fn (): PlanInputs => trialScheduleInputs(race: false, sessions: 2), ['2026-08-10', '2026-09-21']],
    'two runs that hold a tempo' => [fn (): PlanInputs => trialScheduleInputs(race: false, sessions: 2, twoRunQuality: true), ['2026-08-17', '2026-09-28']],
]);

it('drops a count-back trial due in the four weeks after the baseline', function (): void {
    $inputs = trialScheduleInputs(aim: null, raceDay: '2026-10-31');

    expect(TimeTrialSchedule::dueWeeks(planInputsWith($inputs, ['timeTrialAimSec' => 1_500])))->toBe(['2026-08-17', '2026-09-28'])
        ->and(TimeTrialSchedule::dueWeeks($inputs))->toBe(['2026-08-10', '2026-09-28']);
});

it('keeps the four clear weeks after a baseline once it is confirmed and the season has an aim', function (): void {
    $confirmed = trialScheduleInputs(trials: [['date' => '2026-08-11', 'retry' => false, 'skipped' => false, 'baseline' => true]], raceDay: '2026-10-31');
    $schedule = new TimeTrialSchedule($confirmed);

    expect(TimeTrialSchedule::dueWeeks($confirmed))->toBe(['2026-08-10', '2026-09-28'])
        ->and(offeredWeeks($schedule, ['2026-08-17', '2026-08-24', '2026-09-28']))->toBe(['2026-08-17' => 'none', '2026-08-24' => 'none', '2026-09-28' => 'trial']);
});

it('keeps four clear weeks after the week a late baseline landed, not after its due week', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(sessions: 2, raceDay: '2026-10-17'));

    expect(TimeTrialSchedule::dueWeeks(trialScheduleInputs(sessions: 2, raceDay: '2026-10-17')))->toBe(['2026-08-10', '2026-09-14'])
        ->and(offeredWeeks($schedule, ['2026-08-10', '2026-08-17', '2026-08-24', '2026-08-31', '2026-09-07', '2026-09-14', '2026-09-21'], ['2026-08-10', '2026-08-17', '2026-08-24']))
        ->toBe(['2026-08-10' => 'none', '2026-08-17' => 'none', '2026-08-24' => 'none', '2026-08-31' => 'trial', '2026-09-07' => 'none', '2026-09-14' => 'none', '2026-09-21' => 'none']);
});

it('keeps four clear weeks after a stored late baseline, retry included', function (): void {
    $stored = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-09-05', 'retry' => false, 'skipped' => false, 'baseline' => true]], sessions: 2, raceDay: '2026-10-17'));
    $skipped = new TimeTrialSchedule(trialScheduleInputs(trials: [
        ['date' => '2026-09-05', 'retry' => false, 'skipped' => false, 'baseline' => true],
        ['date' => '2026-09-15', 'retry' => false, 'skipped' => true, 'baseline' => false],
    ], sessions: 2, raceDay: '2026-10-17'));

    expect(offeredWeeks($stored, ['2026-09-14', '2026-09-21']))->toBe(['2026-09-14' => 'none', '2026-09-21' => 'none'])
        ->and(offeredWeeks($skipped, ['2026-09-21']))->toBe(['2026-09-21' => 'none']);
});

it('lets a baseline skipped twice hold no clear weeks, so the next count-back trial runs', function (): void {
    $abandoned = new TimeTrialSchedule(trialScheduleInputs(trials: [
        ['date' => '2026-09-01', 'retry' => false, 'skipped' => true, 'baseline' => true],
        ['date' => '2026-09-08', 'retry' => true, 'skipped' => true, 'baseline' => true],
    ], sessions: 2, raceDay: '2026-10-17'));

    expect(offeredWeeks($abandoned, ['2026-09-14']))->toBe(['2026-09-14' => 'trial']);
});

it('offers a skipped late baseline its retry in a count-back due week the clear weeks hold', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-09-08', 'retry' => false, 'skipped' => true, 'baseline' => true]], sessions: 2, raceDay: '2026-10-17'));

    expect($schedule->forWeek(Carbon::parse('2026-09-14'), PlanPhase::Build))->toEqual(new TimeTrial(5_000, 1_500, retry: true, baseline: true));
});

it('marks the trial of the baseline week and its retry as the baseline, and no later trial', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(aim: null));
    $retry = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-08-11', 'retry' => false, 'skipped' => true, 'baseline' => true]], aim: null));

    expect($schedule->forWeek(Carbon::parse('2026-08-10'), PlanPhase::Base)?->baseline)->toBeTrue()
        ->and($schedule->forWeek(Carbon::parse('2026-10-05'), PlanPhase::Build)?->baseline)->toBeFalse()
        ->and($retry->forWeek(Carbon::parse('2026-08-17'), PlanPhase::Base)?->baseline)->toBeTrue();
});

it('runs a 5K for a half marathon goal when the week has no quality slot, aim or not', function (int $sessions, int $distanceM): void {
    $trial = new TimeTrialSchedule(trialScheduleInputs(sessions: $sessions, raceDistanceM: 21_097.5))->forWeek(Carbon::parse('2026-10-05'), PlanPhase::Build);

    expect($trial?->distanceM)->toBe($distanceM)
        ->and($trial?->aimTimeSec)->toBe(1_500);
})->with([
    'two runs, no quality slot' => [2, 5_000],
    'four runs' => [4, 10_000],
]);

it('runs a 5K for a half marathon goal until the single-run cap holds a 10K', function (float $singleRunCapKm, int $distanceM): void {
    $trial = new TimeTrialSchedule(trialScheduleInputs(raceDistanceM: 21_097.5, singleRunCapKm: $singleRunCapKm))->forWeek(Carbon::parse('2026-10-05'), PlanPhase::Build);

    expect($trial?->distanceM)->toBe($distanceM);
})->with([
    'cap under 10 km' => [9.9, 5_000],
    'cap at 10 km' => [10.0, 10_000],
]);

it('offers a 5K with no aim without a supported time, whatever the race', function (): void {
    $trial = new TimeTrialSchedule(trialScheduleInputs(aim: null))->forWeek(Carbon::parse('2026-08-10'), PlanPhase::Base);

    expect($trial?->aimTimeSec)->toBeNull()
        ->and($trial?->distanceM)->toBe(5_000);
});

it('holds a baseline trial out of a deload week and the weeks before the race', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(aim: null));
    $short = planInputsWith(trialScheduleInputs(aim: null), ['raceDate' => Carbon::parse('2026-08-15'), 'seasonEnd' => Carbon::parse('2026-08-15')]);

    expect(offeredWeeks($schedule, ['2026-08-10', '2026-08-17'], deloads: ['2026-08-10']))->toBe(['2026-08-10' => 'none', '2026-08-17' => 'trial'])
        ->and(new TimeTrialSchedule($short)->forWeek(Carbon::parse('2026-08-10'), PlanPhase::Taper))->toBeNull();
});

it('lets a new cycle\'s trial take the week a retry would have used', function (): void {
    $schedule = new TimeTrialSchedule(trialScheduleInputs(trials: [['date' => '2026-09-29', 'retry' => false, 'skipped' => true]]));

    expect($schedule->forWeek(Carbon::parse('2026-10-05'), PlanPhase::Build)?->retry)->toBeFalse();
});

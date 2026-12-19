<?php

declare(strict_types=1);

use App\Enums\IntentVerdict;
use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\PlanProjection;
use Illuminate\Support\Carbon;

const PROJECTION_TODAY = '2026-09-23';

/** @param  list<array{date: string, distance_m: float}>  $runs */
function planProjection(array $runs = [], PlannedSession ...$rows): PlanProjection
{
    $user = User::factory()->make();
    $user->id = 7;

    return new PlanProjection(
        $user,
        Carbon::parse(PROJECTION_TODAY),
        collect($rows)->mapWithKeys(fn (PlannedSession $row): array => [$row->date->toDateString() => $row]),
        collect([new WeeklySnapshot(['user_id' => 7, 'week_ending' => '2026-09-20', 'distance_km' => 20.0, 'runs' => 4])]),
        $runs,
        new RaceGoal()->fill(['distance_m' => 10_000]),
    );
}

function projectionDay(string $date, SessionType $type = SessionType::Easy, int $hardMinutes = 0): PlannedSession
{
    return new PlannedSession(['user_id' => 7, 'date' => $date, 'session_type' => $type, 'status' => PlannedSessionStatus::Planned, 'prescribed_hard_minutes' => $hardMinutes]);
}

it('records a followed day as a run and a grade the rules read, and closes the week on its runs', function (): void {
    $easy = projectionDay('2026-09-24');
    $tempo = projectionDay('2026-09-26', SessionType::Tempo, 20);
    $projection = planProjection([['date' => '2026-09-22', 'distance_m' => 5_000.0]], $easy, $tempo);

    $projection->follow($easy, 6.0, 5.5, false);
    $projection->follow($tempo, 8.0, 8.0, false);
    $projection->closeWeek(Carbon::parse('2026-09-21'));
    $week = ($projection->weeks)(7, '2026-09-28', 6)->first();

    expect($easy->status)->toBe(PlannedSessionStatus::Done)
        ->and($easy->prescribed_km)->toBe(6.0)
        ->and($easy->unfloored_km)->toBe(5.5)
        ->and($easy->intent_verdict)->toBeNull()
        ->and($tempo->intent_verdict)->toBe(IntentVerdict::Hit)
        ->and($projection->ranKmOn('2026-09-26'))->toBe(8.0)
        ->and(($projection->longestRun)(7, Carbon::parse('2026-09-28'), 30))->toBe(8_000.0)
        ->and((float) nonNull($week)->distance_km)->toBe(19.0)
        ->and(nonNull($week)->runs)->toBe(3);
});

it('adds no second run to a day already run, and none to a rest day', function (): void {
    $ran = projectionDay(PROJECTION_TODAY);
    $rest = projectionDay('2026-09-25', SessionType::Rest);
    $projection = planProjection([['date' => PROJECTION_TODAY, 'distance_m' => 5_000.0]], $ran, $rest);

    $projection->follow($ran, 6.0, 6.0, true);
    $projection->follow($rest, 0.0, 0.0, false);

    expect($projection->ranDates())->toBe([PROJECTION_TODAY => true])
        ->and($projection->ranKmOn(PROJECTION_TODAY))->toBe(5.0);
});

it('puts a later week\'s rows in place of what the plan held', function (): void {
    $projection = planProjection([], projectionDay('2026-09-28'), projectionDay('2026-09-29'));

    $projection->plan(['2026-09-28' => projectionDay('2026-09-28', SessionType::Long)]);

    expect($projection->week(Carbon::parse('2026-09-28'))->map(fn (PlannedSession $row): SessionType => $row->session_type)->all())->toBe([SessionType::Long, SessionType::Easy]);
});

it('reads how a week already begun was run once, and takes a week ahead as kept easy', function (): void {
    $projection = planProjection();
    $reads = 0;
    $read = function () use (&$reads): array {
        $reads++;

        return ['ragged' => 2, 'egregious_easy' => 0, 'hot_days' => []];
    };

    expect($projection->executionFrom(Carbon::parse('2026-09-21'), $read)['ragged'])->toBe(2)
        ->and($projection->executionFrom(Carbon::parse('2026-09-21'), $read)['ragged'])->toBe(2)
        ->and($projection->executionFrom(Carbon::parse('2026-09-28'), $read)['ragged'])->toBe(0)
        ->and($reads)->toBe(1);
});

it('knows the longest run before a day, leaving that day out', function (): void {
    $projection = planProjection([['date' => '2026-09-22', 'distance_m' => 8_040.0], ['date' => '2026-09-23', 'distance_m' => 12_000.0]]);

    expect($projection->longestRunKmBefore(Carbon::parse('2026-09-23')))->toBe(8.0)
        ->and($projection->longestRunKmBefore(Carbon::parse('2026-09-22')))->toBe(0.0);
});

it('serves the race it was given', function (): void {
    expect((planProjection()->activeRace)(7)?->distance_m)->toBe(10_000);
});

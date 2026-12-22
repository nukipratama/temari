<?php

declare(strict_types=1);

use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Enums\WeekSizeReason;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\WeekSizeExplainer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-23 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

const WEEK_SIZE_MONDAY = '2026-09-21';

const WEEK_SIZE_DAYS = [SessionType::Easy, SessionType::Rest, SessionType::Easy, SessionType::Rest, SessionType::Easy, SessionType::Rest, SessionType::Long];

/**
 * An athlete who runs easy at 8:18 a km, so thirty minutes is 3.7 km.
 *
 * @param  array<string, mixed>  $season
 */
function weekSizeSeason(array $season, float $longestKm = 14.0, ?int $raceDistanceM = null): Season
{
    $user = User::factory()->create();
    foreach (range(0, 5) as $i) {
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => Carbon::parse('2026-09-20')->subWeeks($i)->toDateString(), 'distance_km' => 20.0, 'runs' => 4]);
    }
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $longestKm * 1000,
        'moving_time' => (int) round($longestKm * 498),
        'elapsed_time' => (int) round($longestKm * 498),
        'start_date_local' => Carbon::parse('2026-09-19 07:00:00'),
    ]);
    $race = $raceDistanceM === null ? null : RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => $raceDistanceM, 'goal_time_sec' => 4_200]);

    return Season::factory()->for($user)->create(['race_goal_id' => $race?->id, 'starts_at' => '2026-08-31', 'ends_at' => '2026-12-13', ...$season]);
}

/** @param  list<SessionType>  $days */
function weekSizeWeek(Season $season, PlanPhase $phase, float $multiplier = 1.0, array $days = WEEK_SIZE_DAYS, string $monday = WEEK_SIZE_MONDAY): void
{
    foreach ($days as $i => $type) {
        PlannedSession::factory()->create(['user_id' => $season->user_id, 'date' => Carbon::parse($monday)->addDays($i)->toDateString(), 'session_type' => $type, 'phase' => $phase, 'volume_multiplier' => $multiplier]);
    }
}

/** @return array{reason: string, changed: bool, line: string, facts: array<string, string>} */
function weekSizeOf(Season $season): array
{
    app()->forgetScopedInstances();
    $explained = nonNull(app(WeekSizeExplainer::class)->explain(nonNull(User::query()->find($season->user_id)), $season, Carbon::today()));
    $facts = [];
    foreach ($explained['facts'] as $fact) {
        $facts[$fact['label']] = "{$fact['value']} | {$fact['note']}";
    }

    return [...$explained, 'facts' => $facts];
}

it('names a recovery week by its cut, and says what holds its long run', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 60.0], longestKm: 12.0);
    weekSizeWeek($season, PlanPhase::Deload, 0.65);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Recovery->value)
        ->and($week['changed'])->toBeTrue()
        ->and($week['line'])->toBe('a recovery week, lighter on purpose.')
        ->and($week['facts']['longest run'])->toBe('8.6 km | a lighter week keeps it to 65% of what your recent runs allow.')
        ->and($week['facts']['to grow'])->toBe('3 steady weeks | run a little more than planned each week and keep the easy runs easy.');
});

it('says the minimum sets the week when the runs sit on it, recovery week included', function (PlanPhase $phase, float $multiplier): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 8.0], longestKm: 5.6);
    weekSizeWeek($season, $phase, $multiplier);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Floor->value)
        ->and($week['changed'])->toBeFalse()
        ->and($week['line'])->toBe('your easy runs sit at the 30-minute minimum, and that sets the size.')
        ->and($week['facts']['built on'])->toBe('8 km a week | your current level. single weeks land above or below it.')
        ->and($week['facts']['shortest easy run'])->toStartWith('30 min | about 3.7 km for you.')
        ->and($week['facts']['shortest long run'])->toBe('4.6 km | a quarter longer than your shortest easy run.')
        ->and($week['facts']['to grow'])->toBe('3 steady weeks | run the weeks as planned and keep the easy runs easy.');
})->with(['build' => [PlanPhase::Build, 1.0], 'recovery' => [PlanPhase::Deload, 0.65]]);

it('never calls a recovery or taper week lighter while the 110% cap keeps it as long as a training week', function (PlanPhase $phase, float $longestKm, ?int $raceDistanceM, WeekSizeReason $reason, string $longestRun): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 8.0, 'volume_floor_km' => $raceDistanceM === null ? null : 8.0], $longestKm, $raceDistanceM);
    weekSizeWeek($season, $phase, 0.65);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe($reason->value)
        ->and($week['changed'])->toBeFalse()
        ->and($week['facts']['longest run'])->toBe("{$longestRun} | at most 10% past your longest of the last 30 days.");
})->with([
    'easy runs on the minimum' => [PlanPhase::Deload, 4.0, null, WeekSizeReason::Floor, '4.4 km'],
    'every run under the minimum' => [PlanPhase::Deload, 3.0, null, WeekSizeReason::Steady, '3.3 km'],
    'taper' => [PlanPhase::Taper, 3.0, 10_000, WeekSizeReason::Steady, '3.3 km'],
]);

it('says short recent runs keep a week small, instead of claiming it holds the level', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 40.0], longestKm: 5.0);
    weekSizeWeek($season, PlanPhase::Build);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::ShortRuns->value)
        ->and($week['changed'])->toBeFalse()
        ->and($week['line'])->toBe('your recent runs are short, so this week stays small.')
        ->and($week['facts']['longest run'])->toBe('5.5 km | at most 10% past your longest of the last 30 days.');
});

it('holds a plan\'s first week to the days it covers before calling the recent runs short', function (float $longestKm, WeekSizeReason $reason): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 40.0], $longestKm);
    weekSizeWeek($season, PlanPhase::Build);
    PlannedSession::query()->where('date', '<', '2026-09-24')->delete();

    expect(weekSizeOf($season)['reason'])->toBe($reason->value);
})->with(['long enough' => [14.0, WeekSizeReason::Steady], 'short' => [5.0, WeekSizeReason::ShortRuns]]);

it('calls a week that still reaches its level steady, though the 110% cap trims its long run', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 40.0], longestKm: 11.0);
    weekSizeWeek($season, PlanPhase::Build);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Steady->value)
        ->and($week['facts'])->toHaveKey('longest run');
});

it('names the recovery week when its cut lands every run on the minimum', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 16.0]);
    weekSizeWeek($season, PlanPhase::Deload, 0.65);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Recovery->value)
        ->and($week['changed'])->toBeTrue()
        ->and($week['facts'])->toHaveKeys(['shortest easy run', 'shortest long run']);
});

it('claims no recent run when the last 30 days hold none, and names the comeback while one runs', function (array $return, WeekSizeReason $reason): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 40.0, ...$return]);
    weekSizeWeek($season, PlanPhase::Build);
    ActivityDetail::query()->delete();

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe($reason->value)
        ->and($week['facts']['longest run'])->toBe('5.3 km | kept short until the last 30 days hold a longer run.');
})->with([
    'no comeback' => [[], WeekSizeReason::Steady],
    'comeback' => [['return_level_km' => 80.0, 'return_break_weeks' => 10, 'return_step' => 1, 'return_step_started_at' => WEEK_SIZE_MONDAY], WeekSizeReason::Comeback],
]);

it('asks a runner on the minimum for a little more where the weeks as planned would not grow the level', function (float $anchorKm, float $longestKm, PlanPhase $phase, float $multiplier): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => $anchorKm], $longestKm);
    weekSizeWeek($season, $phase, $multiplier);

    $week = weekSizeOf($season);

    expect($week['facts'])->toHaveKey('shortest easy run')
        ->and($week['facts']['to grow'])->toBe('3 steady weeks | run a little more than planned each week and keep the easy runs easy.');
})->with([
    'only the recovery week sits on it' => [22.0, 14.0, PlanPhase::Deload, 0.65],
    'the cap takes more off than the minimum adds' => [15.0, 4.5, PlanPhase::Build, 1.0],
]);

it('keeps the recovery line while the long run still drops above its own minimum', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 22.0]);
    weekSizeWeek($season, PlanPhase::Deload, 0.65);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Recovery->value)
        ->and($week['facts'])->toHaveKey('shortest easy run');
});

it('blames the long run\'s minimum in a week with no easy day', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 5.0], longestKm: 5.6);
    weekSizeWeek($season, PlanPhase::Build, days: [SessionType::Tempo, SessionType::Rest, SessionType::Rest, SessionType::Rest, SessionType::Rest, SessionType::Rest, SessionType::Long]);

    $week = weekSizeOf($season);

    expect($week['line'])->toBe('your long run sits at its minimum, and that sets the size.')
        ->and($week['facts'])->not->toHaveKey('shortest easy run');
});

it('never claims the minimum when the 110% cap keeps the runs under it', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 8.0], longestKm: 3.0);
    weekSizeWeek($season, PlanPhase::Build);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Steady->value)
        ->and($week['facts'])->not->toHaveKey('shortest easy run')
        ->and($week['facts']['longest run'])->toBe('3.3 km | at most 10% past your longest of the last 30 days.');
});

it('names the taper, as a change only in its first week, and in race week with no long run', function (PlanPhase $weekBefore, bool $changed): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 30.0, 'volume_floor_km' => 30.0], raceDistanceM: 10_000);
    weekSizeWeek($season, $weekBefore, monday: '2026-09-14');
    weekSizeWeek($season, PlanPhase::Taper, 0.4, [SessionType::Easy, SessionType::Rest, SessionType::Easy, SessionType::Rest, SessionType::Rest, SessionType::Easy, SessionType::Race]);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Taper->value)
        ->and($week['changed'])->toBe($changed)
        ->and($week['line'])->toBe('the taper: less running now, fresher legs on race day.')
        ->and($week['facts']['to grow'])->toBe('after the race | nothing grows during the taper.');
})->with(['first taper week' => [PlanPhase::Peak, true], 'second taper week' => [PlanPhase::Taper, false]]);

it('names the comeback step, as a change only in the week the step starts', function (string $stepStartedAt, bool $changed, string $nextStep): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 25.0, 'return_level_km' => 50.0, 'return_break_weeks' => 10, 'return_step' => 1, 'return_step_started_at' => $stepStartedAt]);
    weekSizeWeek($season, PlanPhase::Build);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Comeback->value)
        ->and($week['changed'])->toBe($changed)
        ->and($week['line'])->toBe('coming back from a break: step 2 of 4.')
        ->and($week['facts']['built on'])->toBe('25 km a week | climbing back to the 50 km a week you ran before the break.')
        ->and($week['facts']['to grow'])->toBe("35 km a week next | after {$nextStep}, if you run at least 75% of the plan.");
})->with(['starts this week' => [WEEK_SIZE_MONDAY, true, '3 weeks'], 'started last week' => ['2026-09-14', false, '2 weeks'], 'in its last week' => ['2026-09-07', false, '1 week']]);

it('leaves the comeback to the numbers while the minimum or the usual volume sets the week', function (): void {
    $ramp = ['return_level_km' => 40.0, 'return_break_weeks' => 4, 'return_step' => 0, 'return_step_started_at' => WEEK_SIZE_MONDAY];
    $floored = weekSizeSeason(['anchor_weekly_volume_km' => 8.0, ...$ramp, 'return_level_km' => 16.0], longestKm: 5.6);
    weekSizeWeek($floored, PlanPhase::Build);
    $usual = weekSizeSeason(['anchor_weekly_volume_km' => 20.0, 'volume_floor_km' => 32.0, ...$ramp], raceDistanceM: 10_000);
    weekSizeWeek($usual, PlanPhase::Base);

    expect(weekSizeOf($floored)['reason'])->toBe(WeekSizeReason::Floor->value)
        ->and(weekSizeOf($floored)['facts']['built on'])->toContain('climbing back to the 16 km')
        ->and(weekSizeOf($usual)['reason'])->toBe(WeekSizeReason::Steady->value)
        ->and(weekSizeOf($usual)['facts']['built on'])->toBe('32 km a week | your current level. single weeks land above or below it.')
        ->and(weekSizeOf($usual)['facts']['to grow'])->toBe('40 km a week next | after 4 weeks, if you run at least 75% of the plan.');
});

it('waits for the comeback to end when the plan already holds more than the old level', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 20.0, 'volume_floor_km' => 42.0, 'return_level_km' => 40.0, 'return_break_weeks' => 4, 'return_step' => 0, 'return_step_started_at' => WEEK_SIZE_MONDAY], raceDistanceM: 10_000);
    weekSizeWeek($season, PlanPhase::Base);

    expect(weekSizeOf($season)['facts']['to grow'])->toBe('after the comeback | your plan already holds more than you ran before the break.');
});

it('says which way the level moved, only in the week it did', function (float $fromKm, WeekSizeReason $reason, string $line): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 24.0, 'anchor_moved_from_km' => $fromKm, 'anchor_moved_on' => WEEK_SIZE_MONDAY]);
    weekSizeWeek($season, PlanPhase::Build);

    $week = weekSizeOf($season);
    $season->update(['anchor_moved_on' => '2026-09-14']);

    expect($week['reason'])->toBe($reason->value)
        ->and($week['changed'])->toBeTrue()
        ->and($week['line'])->toBe($line)
        ->and(weekSizeOf($season)['reason'])->toBe(WeekSizeReason::Steady->value);
})->with([
    'up' => [20.5, WeekSizeReason::Raised, 'your plan moved up this week, from 20.5 to 24 km.'],
    'down' => [33.0, WeekSizeReason::Lowered, 'your plan moved down this week, from 33 to 24 km.'],
]);

it('reads a move too small to print as no move', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 20.14, 'anchor_moved_from_km' => 20.08, 'anchor_moved_on' => WEEK_SIZE_MONDAY]);
    weekSizeWeek($season, PlanPhase::Build);

    expect(weekSizeOf($season)['reason'])->toBe(WeekSizeReason::Steady->value);
});

it('names a race build while the ramp or the long run climbs, and stops once its increases are held', function (float $multiplier, float $longestKm, WeekSizeReason $heldReason): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 26.0, 'volume_floor_km' => 26.0], $longestKm, 10_000);
    weekSizeWeek($season, PlanPhase::Build, $multiplier);

    $week = weekSizeOf($season);
    $season->update(['increases_held' => true]);
    $held = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Building->value)
        ->and($week['changed'])->toBeFalse()
        ->and($week['line'])->toBe('building toward race day, a little more at a time.')
        ->and($held['reason'])->toBe($heldReason->value)
        ->and($held['facts']['to grow'])->toBe('on hold | it waits until your recent runs are scored.');
})->with(['ramp' => [1.16, 20.0, WeekSizeReason::Steady], 'long run under the cap' => [1.0, 8.0, WeekSizeReason::ShortRuns], 'climbing back after the race moved later' => [0.8, 20.0, WeekSizeReason::Steady]]);

it('says a steady week left the level alone, with the long run as long as the plan lets it get', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 120.0], longestKm: 30.0);
    weekSizeWeek($season, PlanPhase::Build);

    $week = weekSizeOf($season);

    expect($week['reason'])->toBe(WeekSizeReason::Steady->value)
        ->and($week['changed'])->toBeFalse()
        ->and($week['line'])->toBe('a steady week, your level hasn\'t moved.')
        ->and($week['facts']['longest run'])->toEndWith('| as long as this plan lets it get.');
});

it('explains nothing for a week with no session, and hands Home only a week that changed', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 24.0]);
    $user = $season->user;
    $explainer = app(WeekSizeExplainer::class);

    expect($explainer->explain($user, $season, Carbon::today()))->toBeNull()
        ->and($explainer->changeFor(User::factory()->create(), Carbon::today()))->toBeNull();

    weekSizeWeek($season, PlanPhase::Build);
    expect($explainer->changeFor($user, Carbon::today()))->toBeNull();

    $season->update(['anchor_moved_from_km' => 20.0, 'anchor_moved_on' => WEEK_SIZE_MONDAY]);
    expect(nonNull($explainer->changeFor($user, Carbon::today()))['reason'])->toBe('raised');
});

it('gives the week\'s step in volume with its reason, for a level that moved or a comeback step', function (array $season, string $line, string $why): void {
    $stepped = weekSizeSeason(['anchor_moved_on' => WEEK_SIZE_MONDAY, ...$season], longestKm: 14.0);
    weekSizeWeek($stepped, PlanPhase::Build);

    expect(app(WeekSizeExplainer::class)->stepFor($stepped->user, Carbon::today()))->toBe(['line' => $line, 'why' => $why]);
})->with([
    'up' => [
        ['anchor_weekly_volume_km' => 24.0, 'anchor_moved_from_km' => 20.0],
        'your plan moved up this week, from 20 to 24 km.',
        'your recent weeks hold it. keep the easy runs easy.',
    ],
    'down' => [
        ['anchor_weekly_volume_km' => 24.0, 'anchor_moved_from_km' => 33.0],
        'your plan moved down this week, from 33 to 24 km.',
        "you've run less than planned lately, so it builds again from where you are.",
    ],
    'comeback step' => [
        ['anchor_weekly_volume_km' => 20.0, 'anchor_moved_from_km' => 13.2, 'return_level_km' => 40.0, 'return_break_weeks' => 12, 'return_step' => 1, 'return_step_started_at' => WEEK_SIZE_MONDAY],
        'coming back from a break: step 2 of 4.',
        'your plan moves from 13.2 to 20 km a week. next is 28 km, after 3 weeks, if you run at least 75% of the plan.',
    ],
]);

it('gives a drop in a recovery week as a step, and says the week is one', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 24.0, 'anchor_moved_from_km' => 33.0, 'anchor_moved_on' => WEEK_SIZE_MONDAY]);
    weekSizeWeek($season, PlanPhase::Deload, 0.65);

    expect(app(WeekSizeExplainer::class)->stepFor($season->user, Carbon::today()))->toBe([
        'line' => 'your plan moved down this week, from 33 to 24 km.',
        'why' => "you've run less than planned lately, so it builds again from where you are. this one is a recovery week too.",
    ])->and(weekSizeOf($season)['reason'])->toBe(WeekSizeReason::Recovery->value);
});

it('gives no step in a week whose volume the athlete sees no move in', function (array $season, PlanPhase $phase, float $longestKm): void {
    $level = weekSizeSeason(['anchor_weekly_volume_km' => 24.0, 'anchor_moved_from_km' => 20.0, 'anchor_moved_on' => WEEK_SIZE_MONDAY, ...$season], $longestKm);
    weekSizeWeek($level, $phase, $phase === PlanPhase::Deload ? 0.65 : 1.0);

    expect(app(WeekSizeExplainer::class)->stepFor($level->user, Carbon::today()))->toBeNull();
})->with([
    'the level held' => [['anchor_moved_on' => '2026-09-14'], PlanPhase::Build, 14.0],
    'a level raised in a recovery week' => [[], PlanPhase::Deload, 14.0],
    'the runs sit on their minimum' => [['anchor_weekly_volume_km' => 8.0, 'anchor_moved_from_km' => 7.0], PlanPhase::Build, 5.6],
    'short recent runs keep it small' => [['anchor_weekly_volume_km' => 40.0], PlanPhase::Build, 5.0],
    'a comeback step the level already held' => [['anchor_moved_from_km' => 24.0, 'return_level_km' => 40.0, 'return_break_weeks' => 12, 'return_step' => 1, 'return_step_started_at' => WEEK_SIZE_MONDAY], PlanPhase::Build, 14.0],
    'a comeback between steps' => [['return_level_km' => 40.0, 'return_break_weeks' => 12, 'return_step' => 1, 'return_step_started_at' => '2026-09-14'], PlanPhase::Build, 14.0],
    'the season opened this week' => [['starts_at' => WEEK_SIZE_MONDAY], PlanPhase::Build, 14.0],
    'a volume floor filled in late' => [['anchor_weekly_volume_km' => 20.0, 'volume_floor_km' => 24.0], PlanPhase::Build, 14.0],
]);

it('does not size the week by a day its race moved away from', function (): void {
    $season = weekSizeSeason(['anchor_weekly_volume_km' => 8.0], longestKm: 5.6);
    weekSizeWeek($season, PlanPhase::Build, days: [SessionType::Rest, SessionType::Rest, SessionType::Easy, SessionType::Rest, SessionType::Rest, SessionType::Rest, SessionType::Rest]);
    PlannedSession::query()->where('user_id', $season->user_id)->where('session_type', SessionType::Easy)->update(['race_moved_ran_km' => 9.0]);

    expect(weekSizeOf($season)['facts'])->not->toHaveKey('shortest easy run');
});

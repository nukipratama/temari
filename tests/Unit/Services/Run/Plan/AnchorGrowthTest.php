<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\PlannedSessionStatus;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\AnchorGrowth;
use App\Services\Run\Plan\ComplianceScorer;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function growthRun(User $user, Carbon $day, float $km, int $secPerKm, int $overCapSec = 0): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => (int) round($km * $secPerKm),
        'elapsed_time' => (int) round($km * $secPerKm),
        'start_date_local' => $day->copy()->setTime(7, 0),
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => $overCapSec],
    ]);
}

function growthAthlete(float $weeklyKm, int $sessions = 4, float $longestKm = 14.0, int $secPerKm = 360, ?string $raceDate = null): User
{
    $user = User::factory()->create();
    foreach (range(0, 11) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subDay()->subWeeks($i)->toDateString(),
            'distance_km' => $weeklyKm,
            'runs' => $sessions,
            'form_status' => 'optimal',
        ]);
    }
    growthRun($user, Carbon::today()->subDays(2), $longestKm, $secPerKm);
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Experienced, 'sessions_per_week' => $sessions]);
    if ($raceDate !== null) {
        RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => 10_000, 'goal_time_sec' => 3_600]);
    }

    return $user;
}

/** Plans the current week, runs it at `$share` of what it asks, and moves to the next Monday. */
function growthWeek(User $user, float $share = 1.0, float $longestKm = 14.0, int $secPerKm = 360, int $overCapSec = 0): float
{
    $monday = Carbon::today();
    app(Periodizer::class)->regenerate($user, $monday);
    $rows = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', [$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()])->orderBy('date')->get();
    $baseline = app(TrainingBaseline::class)->forUser($user, $monday);
    $kmByDate = PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);
    $unflooredKmByDate = PlanRenderer::unflooredKmByDate($rows, $baseline);
    foreach ($rows as $row) {
        $row->update(['prescribed_km' => $kmByDate[$row->date->toDateString()], 'unfloored_km' => $unflooredKmByDate[$row->date->toDateString()], 'status' => PlannedSessionStatus::Done]);
        if (TimeTrial::of($row) instanceof TimeTrial) {
            growthRun($user, $row->date, $kmByDate[$row->date->toDateString()], $secPerKm - 60);
        }
    }
    $easyDay = $rows->first(fn (PlannedSession $row): bool => $row->session_type === SessionType::Easy);
    growthRun($user, nonNull($easyDay)->date, $longestKm, $secPerKm, $overCapSec);

    $ranKm = round(array_sum($kmByDate) * $share, 2);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $monday->copy()->addDays(6)->toDateString(), 'distance_km' => $ranKm, 'runs' => 4, 'form_status' => 'optimal']);
    Carbon::setTestNow($monday->copy()->addWeek()->setTime(8, 0));
    app()->forgetScopedInstances();

    return $ranKm;
}

function growthSeason(User $user): Season
{
    app()->forgetScopedInstances();

    $season = app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    app(SeasonService::class)->growAnchor($season, $user, Carbon::today());

    return $season;
}

/** Turns a planned week into one of `$phase`, a pinned Sunday keeping the phase it was pinned with. */
function growthRephase(User $user, string $monday, PlanPhase $phase, bool $pinnedSunday = false): void
{
    $sunday = Carbon::parse($monday)->addDays(6)->toDateString();
    PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', [$monday, $sunday])->get()
        ->each(fn (PlannedSession $row): bool => $row->update($pinnedSunday && $row->date->toDateString() === $sunday ? ['pinned' => true] : ['phase' => $phase]));
}

/** Regenerates the plan and sizes its first Base, Build or Peak week the way the Plan tab does. */
function growthNextTrainingWeekKm(User $user): float
{
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $rows = PlannedSession::query()->where('user_id', $user->id)->where('date', '>=', Carbon::today()->toDateString())
        ->whereNotIn('phase', [PlanPhase::Deload, PlanPhase::Taper])->orderBy('date')->limit(7)->get();
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());

    return round(array_sum(PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km'])), 2);
}

it('never compounds the plan on itself: an athlete who runs exactly what is asked keeps the anchor', function (?string $raceDate): void {
    $user = growthAthlete(25.0, raceDate: $raceDate);
    $opening = growthSeason($user);
    [$anchorKm, $floorKm] = [$opening->anchor_weekly_volume_km, $opening->volume_floor_km];

    foreach (range(1, 10) as $week) {
        growthWeek($user);
    }

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe($anchorKm)
        ->and(growthSeason($user)->volume_floor_km)->toBe($floorKm);
})->with(['goal-less' => [null], '10K block' => ['2026-12-13']]);

it('lifts the anchor by what the athlete held above the plan, on the third steady week and not before', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    $afterTwo = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);

    $season = growthSeason($user);

    expect($afterTwo)->toBe(25.0)
        ->and($season->anchor_weekly_volume_km)->toEqualWithDelta(28.75, 0.05)
        ->and($season->anchor_moved_on?->toDateString())->toBe('2026-10-12')
        ->and($season->anchor_moved_from_km)->toBe(25.0);
});

it('reads weeks graded run by run as the share of the plan they were run at', function (float $share, float $anchorKm): void {
    $user = growthAthlete(25.0);
    foreach (range(1, 3) as $week) {
        $monday = Carbon::today();
        app(Periodizer::class)->regenerate($user, $monday);
        $rows = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', [$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()])->orderBy('date')->get();
        $ranKm = 0.0;
        foreach ($rows as $row) {
            Carbon::setTestNow($row->date->copy()->setTime(8, 0));
            app()->forgetScopedInstances();
            $baseline = app(TrainingBaseline::class)->forUser($user, $row->date);
            $km = $share * PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km'])[$row->date->toDateString()];
            if ($km > 0.0) {
                growthRun($user, $row->date, $km, 360);
                app(ComplianceScorer::class)->creditIfEarned($user, $row->date, $row->date);
                $ranKm += $km;
            }
        }
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $monday->copy()->addDays(6)->toDateString(), 'distance_km' => $ranKm, 'runs' => 4, 'form_status' => 'optimal']);
        Carbon::setTestNow($monday->copy()->addWeek()->setTime(8, 0));
        app()->forgetScopedInstances();
    }

    expect(growthSeason($user)->anchor_weekly_volume_km)->toEqualWithDelta($anchorKm, 0.05);
})->with(['exactly as written' => [1.0, 25.0], '15% over' => [1.15, 28.75]]);

it('lifts a race season\'s volume floor with the anchor, so the block asks for the level held', function (): void {
    $user = growthAthlete(25.0, raceDate: '2026-12-13');
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }

    $season = growthSeason($user);

    expect($season->anchor_weekly_volume_km)->toBeGreaterThan(27.0)
        ->and($season->volume_floor_km)->toBe($season->anchor_weekly_volume_km);
});

it('grows only on a regeneration, never on an ordinary read', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    $afterRead = app(SeasonService::class)->ensureCurrent($user, Carbon::today())->anchor_weekly_volume_km;

    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect($afterRead)->toBe(25.0)
        ->and(Season::query()->where('user_id', $user->id)->sole()->anchor_weekly_volume_km)->toBeGreaterThan(28.0);
});

it('counts three new weeks before the next rise', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    $first = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    $withRecoveryWeek = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);

    expect($withRecoveryWeek)->toBe($first)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(nonNull($first) * 1.1);
});

it('gives the same anchor with and without a change of weekly sessions when the floors bind', function (float $weeklyKm, int $sessions, int $newSessions): void {
    $anchorAfter = function (bool $change) use ($weeklyKm, $sessions, $newSessions): ?float {
        Carbon::setTestNow('2026-09-21 08:00:00');
        $user = growthAthlete($weeklyKm, sessions: $sessions);
        growthSeason($user);
        foreach (range(1, 3) as $week) {
            growthWeek($user);
        }
        if ($change) {
            TrainingPreference::query()->where('user_id', $user->id)->sole()->update(['sessions_per_week' => $newSessions]);
        }

        return growthSeason($user)->anchor_weekly_volume_km;
    };

    expect($anchorAfter(true))->toBe($anchorAfter(false));
})->with([[26.0, 4, 6], [22.0, 4, 5], [30.0, 4, 6]]);

it('keeps the anchor of an athlete who ran the plan as written when a setting or the race changes afterwards', function (int $sessions, ?string $raceDate, int $distanceM, array $raceEdit): void {
    $user = growthAthlete(30.0, sessions: $sessions, raceDate: $raceDate);
    RaceGoal::query()->where('user_id', $user->id)->first()?->update(['distance_m' => $distanceM]);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user);
    }
    if ($raceEdit === []) {
        TrainingPreference::query()->where('user_id', $user->id)->sole()->update(['sessions_per_week' => 5]);
    } else {
        RaceGoal::query()->where('user_id', $user->id)->sole()->update($raceEdit);
    }

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(30.0);
})->with([
    'goal-less, 3 to 5 runs' => [3, null, 10_000, []],
    'goal-less, 4 to 5 runs' => [4, null, 10_000, []],
    '10K block, 3 to 5 runs' => [3, '2026-12-13', 10_000, []],
    '10K postponed' => [4, '2026-12-13', 10_000, ['race_date' => '2027-02-14']],
    'half shortened to a 10K' => [4, '2026-12-13', 21_097, ['distance_m' => 10_000]],
]);

it('keeps that anchor when each week also held an eased or unscored day that was run in full', function (array $day): void {
    $user = growthAthlete(30.0, sessions: 3);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user);
    }
    PlannedSession::query()->where('user_id', $user->id)->where('session_type', SessionType::Easy)->where('date', '<', Carbon::today()->toDateString())->get()
        ->unique(fn (PlannedSession $row): string => $row->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
        ->each(fn (PlannedSession $row): bool => $row->update($day));
    TrainingPreference::query()->where('user_id', $user->id)->sole()->update(['sessions_per_week' => 5]);

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(30.0);
})->with([
    'eased' => [['clamped_km' => 3.0, 'prescribed_km' => 3.0]],
    'rest advised' => [['prescribed_km' => 0.0]],
    'unscored' => [['prescribed_km' => null, 'unfloored_km' => null]],
]);

it('ignores one big week', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user);
    growthWeek($user, 2.0);
    growthWeek($user);

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(25.0);
});

it('counts a week at 90% of the plan as steady and one below it as a break in the run', function (float $share, bool $rises): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 1.15);
    growthWeek($user, $share);
    growthWeek($user, 1.15);

    expect(growthSeason($user)->anchor_weekly_volume_km > 25.0)->toBe($rises);
})->with([[0.91, true], [0.88, false]]);

it('does not count a week whose easy running went over the heart-rate cap', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15, overCapSec: 3_600);
    growthWeek($user, 1.15);

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(25.0);
});

it('neither counts a recovery week nor lets it break the run', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 0.7);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    growthWeek($user, 0.5);
    $afterRecovery = growthSeason($user)->anchor_weekly_volume_km;
    growthWeek($user, 1.15);

    expect(PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-10-12')->value('phase'))->toBe(PlanPhase::Deload)
        ->and($afterRecovery)->toBe(25.0)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(27.0);
});

it('lifts a low anchor to the level the thirty-minute floors already ask for, once the athlete has held it', function (): void {
    $user = growthAthlete(8.2, sessions: 3, longestKm: 5.6, secPerKm: 498, raceDate: '2026-12-13');
    growthSeason($user);
    $ranKm = [];
    foreach (range(1, 3) as $week) {
        $ranKm[] = growthWeek($user, longestKm: 5.6, secPerKm: 498);
    }

    $anchorKm = growthSeason($user)->anchor_weekly_volume_km;

    expect($ranKm[0])->toBeGreaterThan(10.0)
        ->and($anchorKm)->toBeGreaterThan(8.5)
        ->and($anchorKm)->toBeLessThanOrEqual(max($ranKm));
});

it('keeps the first training week after a rise within 20% of the level held, build ramp included', function (float $weeklyKm, float $share, ?string $raceDate): void {
    $user = growthAthlete($weeklyKm, raceDate: $raceDate);
    $openingKm = growthSeason($user)->anchor_weekly_volume_km;
    $held = [];
    foreach (range(1, 3) as $week) {
        $held[] = growthWeek($user, $share);
    }

    expect(growthNextTrainingWeekKm($user))->toBeLessThanOrEqual(collect($held)->median() * 1.2)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(nonNull($openingKm));
})->with([
    'goal-less' => [25.0, 1.15, null],
    'goal-less far over' => [25.0, 1.8, null],
    'block' => [25.0, 1.3, '2026-12-13'],
    'low volume block' => [14.0, 1.5, '2026-12-13'],
]);

it('lowers the new level until the next training week fits under the 20% limit', function (): void {
    $user = growthAthlete(25.0, raceDate: '2026-12-13');
    growthSeason($user);
    $held = [];
    foreach (range(1, 3) as $week) {
        $held[] = growthWeek($user, 1.15) * 0.85;
    }
    PlannedSession::query()->where('user_id', $user->id)->where('date', '<', Carbon::today()->toDateString())->get()
        ->each(fn (PlannedSession $row): bool => $row->update(['volume_multiplier' => $row->volume_multiplier * 0.85, 'prescribed_km' => $row->prescribed_km * 0.85, 'unfloored_km' => $row->unfloored_km * 0.85]));
    WeeklySnapshot::query()->where('user_id', $user->id)->latest('week_ending')->limit(3)->get()
        ->each(fn (WeeklySnapshot $week): bool => $week->update(['distance_km' => $week->distance_km * 0.85]));
    $limitKm = collect($held)->median() * 1.2;

    $nextKm = growthNextTrainingWeekKm($user);

    expect($nextKm)->toBeLessThanOrEqual($limitKm)
        ->and($nextKm)->toBeGreaterThan($limitKm - 0.5)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(25.0);
});

it('leaves the anchor to the next regeneration when a late run only reconciles the week', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        $ranKm = growthWeek($user, 1.15);
    }
    $lastWeek = WeeklySnapshot::query()->where('user_id', $user->id)->latest('week_ending')->firstOrFail();
    $lastWeek->update(['distance_km' => 10.0]);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $lastWeek->update(['distance_km' => $ranKm]);
    app()->forgetScopedInstances();

    $changed = app(Periodizer::class)->regenerateIfChanged($user, Carbon::today());
    $reconciledKm = Season::query()->where('user_id', $user->id)->sole()->anchor_weekly_volume_km;
    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect($changed)->toBeFalse()
        ->and($reconciledKm)->toBe(25.0)
        ->and(Season::query()->where('user_id', $user->id)->sole()->anchor_weekly_volume_km)->toBeGreaterThan(28.0);
});

it('passes over an adapted recovery week even when its Sunday is pinned from before', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);
    growthRephase($user, '2026-10-05', PlanPhase::Deload, pinnedSunday: true);

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(25.0);
});

it('passes over two recovery weeks between steady ones', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    growthRephase($user, '2026-10-05', PlanPhase::Deload);
    growthWeek($user, 1.15);
    growthWeek($user, 1.15);

    expect(PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-10-12')->value('phase'))->toBe(PlanPhase::Deload)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(28.0);
});

it('ends the run of steady weeks at a taper week', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    growthRephase($user, '2026-09-28', PlanPhase::Taper);

    expect(growthSeason($user)->anchor_weekly_volume_km)->toBe(25.0);
});

it('holds the anchor through the taper after three steady weeks', function (): void {
    $user = growthAthlete(25.0, raceDate: '2026-12-13');
    growthSeason($user);
    foreach (range(1, 10) as $week) {
        growthWeek($user, $week > 8 ? 1.15 : 1.0);
    }

    app(Periodizer::class)->regenerate($user, Carbon::today());

    expect(PlannedSession::query()->where('user_id', $user->id)->where('date', Carbon::today()->toDateString())->value('phase'))->toBe(PlanPhase::Taper)
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBe(25.0);
});

it('never counts the part week a season opens in, even when the anchor moved in it', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    $season = Season::query()->where('user_id', $user->id)->sole();
    $season->forceFill(['starts_at' => '2026-09-24', 'anchor_moved_on' => '2026-09-21']);

    expect(app(AnchorGrowth::class)->levelKm($user, $season, Carbon::today()))->toBeNull();
});

it('grows again once a return from a break has ended', function (): void {
    $user = growthAthlete(25.0);
    $season = growthSeason($user);
    $season->update(['return_level_km' => 30.0, 'return_break_weeks' => 4, 'return_step' => 1, 'return_step_started_at' => '2026-09-07']);
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-19', 'session_type' => SessionType::Long, 'prescribed_km' => 25.0]);
    $ended = growthSeason($user);
    $endedOn = $ended->anchor_moved_on?->toDateString();
    $endedKm = $ended->anchor_weekly_volume_km;
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }

    expect($ended->return_level_km)->toBeNull()
        ->and($endedOn)->toBe('2026-09-21')
        ->and(growthSeason($user)->anchor_weekly_volume_km)->toBeGreaterThan(nonNull($endedKm) * 1.1);
});

it('still lowers the anchor when the athlete falls well short of the plan', function (): void {
    $user = growthAthlete(25.0);
    growthSeason($user);
    foreach (range(1, 6) as $week) {
        growthWeek($user, 0.5);
    }
    $season = growthSeason($user);

    expect($season->anchor_weekly_volume_km)->toBeLessThan(18.0)
        ->and($season->anchor_moved_on)->not->toBeNull();
});

it('holds the anchor while the season holds its increases or ramps back from a break', function (array $state): void {
    $user = growthAthlete(25.0, raceDate: '2026-12-13');
    growthSeason($user);
    foreach (range(1, 3) as $week) {
        growthWeek($user, 1.15);
    }
    $season = Season::query()->where('user_id', $user->id)->firstOrFail();
    $season->forceFill($state);

    expect(app(AnchorGrowth::class)->levelKm($user, $season, Carbon::today()))->toBeNull();
})->with([
    'increases held' => [['increases_held' => true]],
    'return ramp' => [['return_level_km' => 40.0]],
    'no anchor' => [['anchor_weekly_volume_km' => null, 'volume_floor_km' => null]],
]);

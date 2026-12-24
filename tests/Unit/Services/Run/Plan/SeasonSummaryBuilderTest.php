<?php

declare(strict_types=1);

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
use App\Services\Run\Plan\CurrentWeekPlanBuilder;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SeasonSummaryBuilder;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-10 08:00:00'); // a Monday
});
afterEach(fn () => Carbon::setTestNow());

function seasonSummaryBuilder(): SeasonSummaryBuilder
{
    return app(SeasonSummaryBuilder::class);
}

it('caps each scored day before averaging season adherence', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-08-16',
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => '2026-08-10',
        'compliance_score' => 161,
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => '2026-08-11',
        'compliance_score' => 0,
    ]);

    expect(seasonSummaryBuilder()->adherencePct($user, $season))->toBe(50);
});

it('scores the season from its own start day and its first week from the Monday', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create(['race_goal_id' => null, 'starts_at' => '2026-08-05', 'ends_at' => '2026-10-28']);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-04', 'compliance_score' => 0]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-05', 'compliance_score' => 80]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-06', 'compliance_score' => null]);

    expect(seasonSummaryBuilder()->adherencePct($user, $season))->toBe(80)
        ->and(seasonSummaryBuilder()->build($user, $season, Carbon::today())[0]['adherence_pct'])->toBe(40);
});

it('covers every week from season start to season end for a self-scaled season', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-11-02', // 12 weeks later
    ]);

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());

    // week_start's diffInWeeks(starts_at, ends_at) + 1 convention (shared with
    // SeasonPayloadBuilder::seasonPayload()'s "Week X of Y") counts the
    // boundary week on both ends, so a 12-week-later ends_at yields 13 weeks.
    expect($weeks)->toHaveCount(13)
        ->and($weeks[0]['week_start'])->toBe('2026-08-10')
        ->and($weeks[12]['week_start'])->toBe('2026-11-02');
});

it('marks each week general before block open and block from it', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2027-03-01', 'distance_m' => 10_000]);
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'starts_at' => '2026-08-10',
        'ends_at' => '2027-03-01',
    ]);
    $selfScaled = Season::factory()->for(User::factory()->create())->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-11-02',
    ]);

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());

    expect(array_count_values(array_column($weeks, 'zone')))->toBe(['general' => 14, 'block' => 16])
        ->and($weeks[13]['week_start'])->toBe('2026-11-09')
        ->and($weeks[14]['zone'])->toBe('block')
        ->and(array_unique(array_column(seasonSummaryBuilder()->build($selfScaled->user, $selfScaled, Carbon::today()), 'zone')))->toBe(['general']);
});

it('classifies weeks as history, current, or lookahead relative to today', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-07-27', // 2 weeks before "today"
        'ends_at' => '2026-10-19',
    ]);

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());

    expect($weeks[0]['type'])->toBe('history')
        ->and($weeks[1]['type'])->toBe('history')
        ->and($weeks[2]['type'])->toBe('current') // week of 2026-08-10, "today"
        ->and($weeks[3]['type'])->toBe('lookahead');
});

it('gives each week behind the capped mean of its scored days as adherence_pct', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-07-22', // a Wednesday, so the first week opens on the 20th
        'ends_at' => '2026-10-19',
    ]);
    foreach (['2026-07-20' => 161, '2026-07-22' => 60, '2026-07-23' => null, '2026-08-10' => 90] as $date => $score) {
        PlannedSession::factory()->for($user)->create(['date' => $date, 'compliance_score' => $score]);
    }

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());

    expect($weeks[0]['adherence_pct'])->toBe(80)
        ->and($weeks[1]['adherence_pct'])->toBeNull()
        ->and($weeks[3]['type'])->toBe('current')
        ->and($weeks[3]['adherence_pct'])->toBeNull();
});

it('carries a week\'s real distance_km from its WeeklySnapshot as actual_km', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-11-02',
    ]);
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => '2026-08-16', // the first week's Sunday
        'distance_km' => 27.4,
    ]);

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());

    expect($weeks[0]['actual_km'])->toBe(27.4);
});

it('leaves actual_km null for a week with no WeeklySnapshot yet', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-11-02',
    ]);

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());

    expect($weeks[11]['actual_km'])->toBeNull();
});

it('gives a Deload week a lower planned_km than the Build week right before it', function (): void {
    $user = User::factory()->create();
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 5, 'run_days' => null, 'long_run_day' => null]);
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-11-02',
    ]);

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());

    expect($weeks[2]['phase'])->toBe('build')
        ->and($weeks[3]['phase'])->toBe('deload')
        ->and($weeks[3]['planned_km'])->toBeLessThan($weeks[2]['planned_km'])
        ->and($weeks[3]['planned_km'])->toBeGreaterThan(0.0);
});

/** @return array{0: PlannedSession, 1: float} */
function seasonSummaryTempoToday(User $user): array
{
    $row = PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
    ]);
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());

    return [$row, PlanRenderer::coreKmForSession($row, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'])];
}

/** The current week's target is the one Home shows: the days the plan holds, today's ease included. */
it('gives the current week the same target and eased-from figure as Home', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-03',
        'ends_at' => '2026-10-26',
    ]);
    [$row] = seasonSummaryTempoToday($user);
    $row->update(['clamped_km' => 1.0]);

    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());
    $current = nonNull(collect($weeks)->firstWhere('type', 'current'));

    expect($current['planned_km'])->toBe($home['planned_km_this_week'])
        ->and($current['eased_from_km'])->toBe($home['planned_km_eased_from'])
        ->and($current['eased_from_km'])->not->toBeNull()
        ->and($weeks[0]['eased_from_km'])->toBeNull()
        ->and($weeks[2]['eased_from_km'])->toBeNull();
});

/** A reactive deload reads the same on Plan's header, the season list and Home, with the arc as eased-from. */
it('shows a reactively deloaded current week at its held target, the arc figure as eased-from, future weeks unchanged', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-03',
        'ends_at' => '2026-10-26',
    ]);
    $arc = collect(seasonSummaryBuilder()->plannedWeeks($user, $season))
        ->mapWithKeys(fn (array $w): array => [$w['week_start']->toDateString() => $w]);
    $arcCurrent = nonNull($arc['2026-08-10']);
    expect($arcCurrent['phase'])->not->toBe(PlanPhase::Deload);

    foreach (range(0, 6) as $offset) {
        PlannedSession::factory()->for($user)->create([
            'date' => Carbon::parse('2026-08-10')->addDays($offset)->toDateString(),
            'phase' => PlanPhase::Deload,
            'session_type' => in_array($offset, [1, 3, 6], true) ? SessionType::Rest : SessionType::Easy,
        ]);
    }

    $home = nonNull(app(CurrentWeekPlanBuilder::class)->forUser($user, Carbon::today()));
    $weeks = collect(seasonSummaryBuilder()->build($user, $season, Carbon::today()))->keyBy('week_start');
    $currentWeek = nonNull($weeks['2026-08-10']);
    $nextWeek = nonNull($weeks['2026-08-17']);
    $arcNext = nonNull($arc['2026-08-17']);

    expect($home['phase'])->toBe('deload')
        ->and($currentWeek['phase'])->toBe('deload')
        ->and($currentWeek['planned_km'])->toBe($home['planned_km_this_week'])
        ->and($currentWeek['eased_from_km'])->toBe(round($arcCurrent['planned_km'], 1))
        ->and($nextWeek['planned_km'])->toBe(round($arcNext['planned_km'], 1))
        ->and($nextWeek['phase'])->toBe($arcNext['phase']->value)
        ->and($nextWeek['eased_from_km'])->toBeNull();
});

/** A past day counts the km it was credited, so its recorded ease no longer moves the week total. */
it('counts a past eased day at its credited km, not at its eased ask', function (): void {
    Carbon::setTestNow('2026-08-12 08:00:00'); // Wednesday of the same week as beforeEach's Monday
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-03',
        'ends_at' => '2026-10-26',
    ]);
    $row = PlannedSession::factory()->for($user)->create([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
    ]);
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $storedKm = PlanRenderer::coreKmForSession($row, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled']);
    $row->update(['clamped_km' => 1.0]);
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => '2026-08-10 07:00:00',
        'distance' => 3_000,
    ]);

    $weeks = seasonSummaryBuilder()->build($user, $season, Carbon::today());
    $current = nonNull(collect($weeks)->firstWhere('type', 'current'));

    expect($storedKm)->toBeGreaterThan(1.0)
        ->and($current['eased_from_km'])->toBeNull()
        ->and($current['planned_km'])->toBe(3.0);
});

it('names nothing on a week whose eased day kept its distance', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => null,
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-11-02',
    ]);
    [$row, $storedKm] = seasonSummaryTempoToday($user);
    $row->update(['clamped_km' => $storedKm]);

    expect(seasonSummaryBuilder()->build($user, $season, Carbon::today())[0]['eased_from_km'])->toBeNull();
});

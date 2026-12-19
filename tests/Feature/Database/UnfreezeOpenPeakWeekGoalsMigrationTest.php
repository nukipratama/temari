<?php

declare(strict_types=1);

use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-19 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

function runUnfreezeOpenPeakWeekGoalsMigration(): void
{
    $migration = require base_path('database/migrations/2026_12_19_000000_unfreeze_open_peak_week_goals.php');
    $migration->up();
}

function frozenGoalIn(string $endsAt, string $metric = SeasonService::PEAK_WEEKLY_KM_METRIC, float $bestWeekKm = 20.0): SeasonGoal
{
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create(['starts_at' => '2026-10-05', 'ends_at' => $endsAt]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-12-13', 'distance_km' => $bestWeekKm]);

    return SeasonGoal::factory()->for($season)->create(['metric' => $metric, 'target' => 30.0, 'target_frozen_at' => '2026-12-14 01:00:00']);
}

it('unfreezes a peak-week goal not yet reached in a season still open, so the next regeneration sizes it again', function (string $endsAt): void {
    $goal = frozenGoalIn($endsAt);

    runUnfreezeOpenPeakWeekGoalsMigration();
    runUnfreezeOpenPeakWeekGoalsMigration();

    expect($goal->refresh()->target_frozen_at)->toBeNull()
        ->and($goal->target)->toBe(30.0);
})->with([
    'race in the weeks ahead' => ['2027-02-14'],
    'race today' => ['2026-12-19'],
]);

it('leaves frozen a reached peak-week goal, a closed season\'s goal and every other goal', function (string $endsAt, string $metric, float $bestWeekKm): void {
    $goal = frozenGoalIn($endsAt, $metric, $bestWeekKm);

    runUnfreezeOpenPeakWeekGoalsMigration();

    expect($goal->refresh()->target_frozen_at?->toDateTimeString())->toBe('2026-12-14 01:00:00');
})->with([
    'reached' => ['2027-02-14', SeasonService::PEAK_WEEKLY_KM_METRIC, 30.0],
    'season closed' => ['2026-12-18', SeasonService::PEAK_WEEKLY_KM_METRIC, 20.0],
    'another goal' => ['2027-02-14', 'season_race_goal_met', 20.0],
]);

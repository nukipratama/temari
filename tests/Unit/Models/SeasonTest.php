<?php

declare(strict_types=1);

use App\Enums\SeasonPerformance;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

it('belongs to a user', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create();

    expect($season->user)->toBeInstanceOf(User::class)
        ->and($season->user->is($user))->toBeTrue();
});

it('optionally belongs to a race goal', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create();
    $season = Season::factory()->for($user)->create(['race_goal_id' => $race->id]);

    expect($season->raceGoal)->toBeInstanceOf(RaceGoal::class)
        ->and($season->raceGoal?->is($race))->toBeTrue();
});

it('is self-scaled when it has no race goal', function (): void {
    $season = Season::factory()->create(['race_goal_id' => null]);

    expect($season->race_goal_id)->toBeNull();
});

it('casts starts_at and ends_at to dates', function (): void {
    $season = Season::factory()->make([
        'starts_at' => '2026-08-10',
        'ends_at' => '2026-11-02',
    ]);

    expect($season->starts_at)->toBeInstanceOf(Carbon::class)
        ->and($season->ends_at)->toBeInstanceOf(Carbon::class);
});

it('sizes its weeks from the anchor, or from a race season\'s volume floor where that is higher', function (?float $anchorKm, ?float $floorKm, float $levelKm): void {
    expect(Season::factory()->make(['anchor_weekly_volume_km' => $anchorKm, 'volume_floor_km' => $floorKm])->levelKm())->toBe($levelKm);
})->with([[20.0, null, 20.0], [20.0, 32.5, 32.5], [20.0, 15.0, 20.0], [null, null, 0.0]]);

it('casts under_ready_noted_at and block_goals_appended_at to datetimes, null until stamped', function (): void {
    $season = Season::factory()->make();
    $stamped = Season::factory()->make([
        'under_ready_noted_at' => '2026-08-10 08:00:00',
        'block_goals_appended_at' => '2026-08-10 08:00:00',
    ]);

    expect($season->under_ready_noted_at)->toBeNull()
        ->and($season->block_goals_appended_at)->toBeNull()
        ->and($stamped->under_ready_noted_at)->toBeInstanceOf(Carbon::class)
        ->and($stamped->block_goals_appended_at)->toBeInstanceOf(Carbon::class);
});

it('has many season goals', function (): void {
    $season = Season::factory()->create();
    SeasonGoal::factory()->for($season)->count(3)->sequence(
        ['metric' => 'season_sessions_completed'],
        ['metric' => 'season_quality_completed'],
        ['metric' => 'season_longest_long_run_km'],
    )->create();

    expect($season->goals)->toHaveCount(3)
        ->and($season->goals->first())->toBeInstanceOf(SeasonGoal::class);
});

it('reads a legacy season without a settled record as null, and casts a settled one', function (): void {
    $legacy = Season::factory()->create();
    $settled = Season::factory()->create([
        'process_pct' => '82',
        'performance_state' => 'pending',
        'record_settled_at' => '2026-10-05 08:00:00',
    ]);

    expect($legacy->refresh()->process_pct)->toBeNull()
        ->and($legacy->refresh()->performance_state)->toBeNull()
        ->and($legacy->refresh()->record_settled_at)->toBeNull()
        ->and($settled->refresh()->process_pct)->toBeInt()->toBe(82)
        ->and($settled->refresh()->performance_state)->toBe(SeasonPerformance::Pending)
        ->and($settled->refresh()->record_settled_at)->toBeInstanceOf(Carbon::class);
});

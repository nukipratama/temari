<?php

declare(strict_types=1);

use App\Enums\RaceOutcome;
use App\Models\RaceGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-06 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** @param  array<string, mixed>  $attributes */
function pacedRace(array $attributes = [], bool $demo = false): RaceGoal
{
    return RaceGoal::factory()->for(User::factory()->create(['is_demo' => $demo]))->create([
        'race_date' => '2026-12-20',
        'distance_m' => 10_000,
        'goal_time_sec' => 3_660,
        'completed_at' => null,
        'outcome' => RaceOutcome::Pending,
        ...$attributes,
    ]);
}

it('sets a race\'s pacing up to and on race day', function (string $today): void {
    Carbon::setTestNow($today);
    $race = pacedRace();

    $this->actingAs($race->user)->patch("/race/{$race->id}/pacing", ['position' => -4])->assertRedirect()->assertSessionHasNoErrors();

    expect($race->refresh()->pacing_position)->toBe(-4);
})->with(['2026-12-06 08:00:00', '2026-12-20 05:30:00']);

it('fixes pacing once the race is over', function (array $attributes, string $today): void {
    Carbon::setTestNow($today);
    $race = pacedRace($attributes);

    $this->actingAs($race->user)->patch("/race/{$race->id}/pacing", ['position' => -4])->assertSessionHasErrors('position');

    expect($race->refresh()->pacing_position)->toBeNull();
})->with([
    'the day after' => [[], '2026-12-21 06:00:00'],
    'result recorded' => [['outcome' => RaceOutcome::Confirmed, 'finish_time_sec' => 3_650], '2026-12-20 09:00:00'],
    'completed' => [['completed_at' => '2026-12-20 10:00:00'], '2026-12-20 11:00:00'],
]);

it('rejects a position past the cap', function (): void {
    $race = pacedRace();

    $this->actingAs($race->user)->patch("/race/{$race->id}/pacing", ['position' => 7])->assertSessionHasErrors('position');
});

it('hides another athlete\'s race', function (): void {
    $race = pacedRace();

    $this->actingAs(User::factory()->create())->patch("/race/{$race->id}/pacing", ['position' => -4])->assertForbidden();
});

it('refuses the demo athlete', function (): void {
    $race = pacedRace(demo: true);

    $this->actingAs($race->user)->patch("/race/{$race->id}/pacing", ['position' => -4], ['X-Inertia' => 'true'])->assertSessionHasErrors('demo');
    expect($race->refresh()->pacing_position)->toBeNull();
});

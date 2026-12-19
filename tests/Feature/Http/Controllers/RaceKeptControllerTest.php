<?php

declare(strict_types=1);

use App\Enums\RaceIntent;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Plan\RaceGoalService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('remembers that the athlete keeps their target or date, and leaves the race as it is', function (string $kept, string $column, string $other): void {
    $race = RaceGoal::factory()->create();

    $this->actingAs($race->user)->post("/race/{$race->id}/kept", ['kept' => $kept])->assertRedirect()->assertSessionHasNoErrors();

    $saved = RaceGoal::query()->findOrFail($race->id);
    expect($saved->{$column})->not->toBeNull()
        ->and($saved->{$other})->toBeNull()
        ->and($saved->only(['goal_time_sec', 'distance_m']))->toBe($race->only(['goal_time_sec', 'distance_m']))
        ->and($saved->race_date->toDateString())->toBe($race->race_date->toDateString());
})->with([['target', 'target_kept_at', 'date_kept_at'], ['date', 'date_kept_at', 'target_kept_at']]);

it('forgets both once the date or target changes, and not on a new name', function (string $raceDate, int $goalTimeSec, string $name, bool $kept): void {
    $race = RaceGoal::factory()->create(['race_date' => '2030-01-06', 'goal_time_sec' => 3_000, 'name' => 'City 10K', 'target_kept_at' => now(), 'date_kept_at' => now()]);

    app(RaceGoalService::class)->submit($race->user, ['race_date' => $raceDate, 'distance_m' => $race->distance_m, 'goal_time_sec' => $goalTimeSec, 'name' => $name], RaceIntent::Update);

    $race->refresh();
    expect($race->target_kept_at !== null)->toBe($kept)->and($race->date_kept_at !== null)->toBe($kept);
})->with([
    'target' => ['2030-01-06', 3_300, 'City 10K', false],
    'date' => ['2030-02-03', 3_000, 'City 10K', false],
    'name' => ['2030-01-06', 3_000, 'Another 10K', true],
]);

it('rejects anything but the target and the date', function (): void {
    $race = RaceGoal::factory()->create();

    $this->actingAs($race->user)->post("/race/{$race->id}/kept", ['kept' => 'distance'])->assertSessionHasErrors('kept');
});

it('finds neither another athlete\'s race nor a finished one', function (): void {
    $race = RaceGoal::factory()->completed()->create();

    $this->actingAs($race->user)->post("/race/{$race->id}/kept", ['kept' => 'date'])->assertNotFound();
    $this->actingAs(User::factory()->create())->post("/race/{$race->id}/kept", ['kept' => 'date'])->assertNotFound();
    $this->actingAs(User::factory()->create())->post("/race/{$race->id}/kept")->assertNotFound();
});

it('refuses the demo athlete', function (): void {
    $race = RaceGoal::factory()->for(User::factory()->create(['is_demo' => true]))->create();

    $this->actingAs($race->user)->post("/race/{$race->id}/kept", ['kept' => 'date'], ['X-Inertia' => 'true'])->assertSessionHasErrors('demo');
    expect($race->refresh()->date_kept_at)->toBeNull();
});

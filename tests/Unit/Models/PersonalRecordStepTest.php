<?php

declare(strict_types=1);

use App\Enums\PrCategory;
use App\Models\Activity;
use App\Models\PersonalRecordStep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('casts its columns to their domain types', function (): void {
    $step = new PersonalRecordStep([
        'user_id' => '3',
        'activity_id' => '7',
        'category' => '10km',
        'value_sec' => '2900.5',
        'set_at' => '2026-04-09 06:20:30',
    ]);

    expect($step->user_id)->toBe(3)
        ->and($step->activity_id)->toBe(7)
        ->and($step->category)->toBe(PrCategory::Km10)
        ->and($step->value_sec)->toBe(2900.5)
        ->and(data_get($step->toArray(), 'set_at'))->toBe('2026-04-09T06:20:30');
});

it('belongs to a user and to the run that set it', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $step = PersonalRecordStep::factory()->forActivity($activity)->create();

    expect($step->user->is($user))->toBeTrue()
        ->and($step->activity?->is($activity))->toBeTrue();
});

it('keeps the step with no run when its run is deleted', function (): void {
    $activity = Activity::factory()->create();
    $step = PersonalRecordStep::factory()->forActivity($activity)->create();

    $activity->delete();

    expect(nonNull($step->fresh())->activity_id)->toBeNull();
});

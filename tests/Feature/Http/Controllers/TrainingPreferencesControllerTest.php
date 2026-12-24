<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Models\TrainingPreference;
use App\Models\PlannedSession;
use Illuminate\Support\Carbon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validPreferencesPayload(array $overrides = []): array
{
    return [
        'experience_level' => 'returning',
        'sessions_per_week' => 4,
        'run_days' => [1, 3, 5, 6],
        'long_run_day' => 6,
        ...$overrides,
    ];
}

it('creates a training_preferences row', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/training-preferences', validPreferencesPayload())
        ->assertRedirect()
        ->assertSessionMissing(['success', 'info']);

    $preference = TrainingPreference::query()->where('user_id', $user->id)->firstOrFail();

    expect($preference->experience_level)->toBe(ExperienceLevel::Returning)
        ->and($preference->sessions_per_week)->toBe(4)
        ->and($preference->run_days)->toBe([1, 3, 5, 6])
        ->and($preference->long_run_day)->toBe(6);
});

it('ignores the removed goal type from a settings page opened before the deploy', function (?string $goalType): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/training-preferences', validPreferencesPayload(['goal_type' => $goalType]))
        ->assertSessionHasNoErrors()
        ->assertSessionMissing(['success', 'info']);

    expect(TrainingPreference::query()->where('user_id', $user->id)->value('sessions_per_week'))->toBe(4);
})->with(['an old option' => 'race', 'an unknown value' => 'glory', 'null' => null]);

it('updates the existing row in place rather than creating a second one', function (): void {
    $user = User::factory()->create();
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 3]);

    $this->actingAs($user)
        ->patch('/settings/training-preferences', validPreferencesPayload(['sessions_per_week' => 5, 'run_days' => [0, 1, 3, 5, 6]]))
        ->assertRedirect();

    expect(TrainingPreference::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(TrainingPreference::query()->where('user_id', $user->id)->value('sessions_per_week'))->toBe(5);
});

it('clears a field back to null, handing control back to the behavioral fallback', function (): void {
    $user = User::factory()->create();
    TrainingPreference::factory()->for($user)->create(['sessions_per_week' => 5, 'run_days' => [0, 1, 3, 5, 6], 'long_run_day' => 6]);

    $this->actingAs($user)
        ->patch('/settings/training-preferences', [])
        ->assertRedirect();

    $preference = TrainingPreference::query()->where('user_id', $user->id)->firstOrFail();
    expect($preference->sessions_per_week)->toBeNull()
        ->and($preference->run_days)->toBeNull()
        ->and($preference->long_run_day)->toBeNull();
});

/**
 * Run days, session count and long-run day decide the shape of every week
 * WeekPlanBuilder emits. Saving them and having nothing change until Monday
 * made the setting look broken.
 */
it('reshapes the plan onto the run days just saved', function (): void {
    Carbon::setTestNow('2026-09-08 10:00:00'); // a Tuesday
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/training-preferences', [
        'experience_level' => 'experienced',
        'sessions_per_week' => 3,
        'run_days' => [1, 3, 5],
        'long_run_day' => 5,
    ])->assertSessionHasNoErrors();

    $nextWeek = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeek();
    $trainingDows = PlannedSession::query()
        ->where('user_id', $user->id)
        ->whereBetween('date', [$nextWeek->toDateString(), $nextWeek->copy()->addDays(6)->toDateString()])
        ->get()
        ->reject(fn (PlannedSession $s): bool => $s->session_type->value === 'rest')
        ->map(fn (PlannedSession $s): int => (int) $s->date->dayOfWeekIso - 1)
        ->sort()
        ->values()
        ->all();

    expect($trainingDows)->toBe([1, 3, 5]);

    Carbon::setTestNow();
});

it('rejects a sessions_per_week outside the supported 2-6 range', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/training-preferences', validPreferencesPayload(['sessions_per_week' => 7, 'run_days' => null, 'long_run_day' => null]))
        ->assertSessionHasErrors('sessions_per_week');
});

it('answers the 11th preferences save within a minute with 429', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)->patchJson('/settings/training-preferences', ['sessions_per_week' => 9])->assertUnprocessable();
    }

    $this->actingAs($user)->patchJson('/settings/training-preferences', ['sessions_per_week' => 9])->assertTooManyRequests();
});

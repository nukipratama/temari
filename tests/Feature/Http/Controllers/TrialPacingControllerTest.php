<?php

declare(strict_types=1);

use App\Enums\PaceBand;
use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-06 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** @param  array<string, mixed>  $attributes */
function pacedTrialDay(array $attributes = [], bool $demo = false): PlannedSession
{
    return PlannedSession::factory()->for(User::factory()->create(['is_demo' => $demo]))->create([
        'date' => '2026-12-20',
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 61,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 366,
        'prescription_race_context' => new TimeTrial(10_000, 3_660)->context(),
        'status' => PlannedSessionStatus::Planned,
        ...$attributes,
    ]);
}

it('sets a trial\'s pacing up to and on its day', function (string $today): void {
    Carbon::setTestNow($today);
    $trial = pacedTrialDay();

    $this->actingAs($trial->user)->patch("/plan/sessions/{$trial->id}/pacing", ['position' => -2])->assertRedirect()->assertSessionHasNoErrors();

    expect($trial->refresh()->pacing_position)->toBe(-2);
})->with(['2026-12-06 08:00:00', '2026-12-20 05:30:00']);

it('takes pacing only on a trial still to run', function (array $attributes): void {
    $trial = pacedTrialDay($attributes);

    $this->actingAs($trial->user)->patch("/plan/sessions/{$trial->id}/pacing", ['position' => -2])->assertSessionHasErrors('position');

    expect($trial->refresh()->pacing_position)->toBeNull();
})->with([
    'not a trial' => [['prescription_race_context' => null]],
    'already run' => [['status' => PlannedSessionStatus::Done]],
    'day passed' => [['date' => '2026-12-05']],
]);

it('asks for a retry while the plan is regenerating', function (): void {
    $trial = pacedTrialDay();
    expect(Cache::lock("plan-reconciliation:{$trial->user_id}", 10)->get())->toBeTrue();
    Sleep::fake(syncWithCarbon: true);

    $this->actingAs($trial->user)->patch("/plan/sessions/{$trial->id}/pacing", ['position' => -2])
        ->assertRedirect()->assertSessionHas('info', 'The plan is updating right now. Reload and try your edit again.');
    expect($trial->refresh()->pacing_position)->toBeNull();
});

it('hides another athlete\'s day', function (): void {
    $trial = pacedTrialDay();

    $this->actingAs(User::factory()->create())->patch("/plan/sessions/{$trial->id}/pacing", ['position' => -2])->assertForbidden();
});

it('refuses the demo athlete', function (): void {
    $trial = pacedTrialDay(demo: true);

    $this->actingAs($trial->user)->patch("/plan/sessions/{$trial->id}/pacing", ['position' => -2], ['X-Inertia' => 'true'])->assertSessionHasErrors('demo');
    expect($trial->refresh()->pacing_position)->toBeNull();
});

<?php

declare(strict_types=1);

use App\Enums\PlannedSessionStatus;
use App\Enums\PlanOverrideKind;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\ReadinessCeiling;
use App\Services\Run\Plan\ClampNarrationContext;
use App\Services\Run\Plan\RestClampRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function tiredUser(): User
{
    $user = User::factory()->create();
    seedDemandingRunYesterday($user);

    return $user;
}

function clampDay(User $user, string $type = 'interval', bool $pinned = false): PlannedSession
{
    return PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => $type,
        'pinned' => $pinned,
    ]);
}

/** @return array{ceiling: ReadinessCeiling, original: SessionType, clamped_to: SessionType, has_run_today: bool, readiness_reasons: list<string>, readiness_inputs: array<string, mixed>, decision_source: string}|null */
function resolveClamp(User $user): ?array
{
    return app(ClampNarrationContext::class)->forUserOn($user->id, Carbon::today());
}

it('resolves the facts a clamp explanation is written from', function (): void {
    $user = tiredUser();
    clampDay($user);

    $context = nonNull(resolveClamp($user));

    expect($context['original'])->toBe(SessionType::Interval)
        ->and($context['clamped_to'])->toBe(SessionType::Easy)
        ->and($context['ceiling'])->toBe(ReadinessCeiling::ModerateOk)
        ->and($context['has_run_today'])->toBeFalse();
});

it('reports a run already logged today, which is usually the reason', function (): void {
    $user = tiredUser();
    clampDay($user);
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::today()->setHour(7),
    ]);

    expect(nonNull(resolveClamp($user))['has_run_today'])->toBeTrue();
});

it('resolves nothing when the day already fits under the ceiling', function (): void {
    $user = User::factory()->create();
    clampDay($user, 'easy');

    expect(resolveClamp($user))->toBeNull();
});

/**
 * The pace-only ease is rule-based only (see `RestClampRecorder`) and never
 * requests `plan_clamp_voice`: an Easy day at EasyOnly already fits under the
 * ceiling as far as this resolver is concerned, the same as the untired case
 * above.
 */
it('resolves nothing for the pace-ease boundary — an Easy day at an EasyOnly ceiling', function (): void {
    $user = User::factory()->create();
    WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => Carbon::today()->endOfWeek(Carbon::SUNDAY)->toDateString(),
        'form_status' => 'fatigued',
        'monotony' => 1.0,
    ]);
    clampDay($user, 'easy');

    expect(resolveClamp($user))->toBeNull();
});

it('explains the step-down on a pinned day too, since the renderer advises it there', function (): void {
    $user = tiredUser();
    clampDay($user, pinned: true);

    expect(resolveClamp($user))->not->toBeNull();
});

it('resolves nothing on a race day the athlete has already run, and keeps the race as planned', function (): void {
    $user = User::factory()->create();
    $session = clampDay($user, 'race', pinned: true);
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::today()->setHour(7),
    ]);

    expect(resolveClamp($user))->toBeNull()
        ->and($session->refresh()->session_type)->toBe(SessionType::Race);
});

it('resolves nothing once a run has credited the day, where the plan shows the result and no step-down', function (): void {
    $user = tiredUser();
    clampDay($user)->update(['status' => PlannedSessionStatus::Partial]);
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::today()->setHour(7),
    ]);

    expect(resolveClamp($user))->toBeNull();
});

it('uses the recorded reason after a run', function (): void {
    $user = tiredUser();
    $session = clampDay($user);

    app(RestClampRecorder::class)->record($user, Carbon::today());
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::today()->setHour(7),
    ]);

    $context = nonNull(resolveClamp($user));

    expect(data_get($session->refresh()->readiness_assessment, 'reasons'))->toContain('demanding_session_within_24h')
        ->and($context['decision_source'])->toBe('recorded')
        ->and($context['clamped_to'])->toBe(SessionType::Easy)
        ->and($context['readiness_reasons'])->toContain('demanding_session_within_24h')
        ->and($context['readiness_reasons'])->not->toContain('already_ran_today');
});

it('reads a recorded snapshot that carries a retired feedback input and reason codes', function (): void {
    $user = User::factory()->create();
    $session = clampDay($user);
    $session->forceFill([
        'clamped_km' => 3.6,
        'readiness_assessment' => [
            'ceiling' => 'easy_only',
            'reasons' => ['severe_fatigue_or_soreness_reported', 'stale_recovery_feedback_not_applied'],
            'inputs' => ['recovery_feedback' => ['freshness' => 'current', 'fatigue' => 'severe']],
        ],
    ])->save();

    $context = nonNull(resolveClamp($user));

    expect($context['decision_source'])->toBe('recorded')
        ->and($context['ceiling'])->toBe(ReadinessCeiling::EasyOnly)
        ->and($context['clamped_to'])->toBe(SessionType::Easy)
        ->and($context['readiness_reasons'])->toBe(['severe_fatigue_or_soreness_reported', 'stale_recovery_feedback_not_applied'])
        ->and($context['readiness_inputs'])->toHaveKey('recovery_feedback');
});

it('reads a row left with a rest snapshot from before the rest clamp was removed live', function (): void {
    $user = tiredUser();
    $session = clampDay($user);
    $session->forceFill([
        'readiness_assessment' => [
            'ceiling' => 'rest',
            'reasons' => ['illness_reported'],
            'inputs' => ['recovery_feedback' => ['freshness' => 'current', 'illness' => true]],
        ],
    ])->save();

    $context = nonNull(resolveClamp($user));

    expect($context['decision_source'])->toBe('live')
        ->and($context['ceiling'])->not->toBe(ReadinessCeiling::Rest)
        ->and($context['clamped_to'])->toBe(SessionType::Easy)
        ->and($context['readiness_reasons'])->not->toContain('illness_reported');
});

it('resolves nothing when there is no session, or no user at all', function (): void {
    $user = User::factory()->create();

    expect(resolveClamp($user))->toBeNull()
        ->and(app(ClampNarrationContext::class)->forUserOn(404, Carbon::today()))->toBeNull();
});

it('decides a live day from the readiness assessment its caller already holds', function (): void {
    $user = User::factory()->create();
    clampDay($user);
    $held = ['ceiling' => 'easy_only', 'reasons' => ['form_overreaching'], 'inputs' => ['form_status' => 'overreaching']];

    $context = nonNull(app(ClampNarrationContext::class)->forUserOn($user->id, Carbon::today(), $held));

    expect(resolveClamp($user))->toBeNull()
        ->and($context['ceiling'])->toBe(ReadinessCeiling::EasyOnly)
        ->and($context['readiness_reasons'])->toBe(['form_overreaching'])
        ->and($context['readiness_inputs'])->toBe(['form_status' => 'overreaching'])
        ->and($context['decision_source'])->toBe('live');
});

it('keeps a recorded ease over the assessment its caller holds', function (): void {
    $user = User::factory()->create();
    clampDay($user)->update([
        'clamped_km' => 6.0,
        'readiness_assessment' => ['ceiling' => 'moderate_ok', 'reasons' => ['demanding_session_within_24h'], 'inputs' => []],
    ]);

    $context = nonNull(app(ClampNarrationContext::class)->forUserOn($user->id, Carbon::today(), ['ceiling' => 'rest', 'reasons' => [], 'inputs' => []]));

    expect($context['ceiling'])->toBe(ReadinessCeiling::ModerateOk)
        ->and($context['decision_source'])->toBe('recorded');
});

it('resolves nothing for a quality day already prescribed as an easy run', function (): void {
    $user = tiredUser();
    clampDay($user)->update(['prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null]);

    expect(resolveClamp($user))->toBeNull();
});

it('resolves nothing on a day the athlete chose to run as written', function (): void {
    $user = tiredUser();
    clampDay($user);
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString(),
        'override_kind' => PlanOverrideKind::ReadinessEase,
        'override_date' => Carbon::today()->toDateString(),
    ]);

    expect(resolveClamp($user))->toBeNull();
});

it('explains the ease again on an overridden day once the ceiling drops below moderate', function (): void {
    $user = tiredUser();
    clampDay($user);
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => Carbon::today()->startOfWeek(Carbon::MONDAY)->toDateString(),
        'override_kind' => PlanOverrideKind::ReadinessEase,
        'override_date' => Carbon::today()->toDateString(),
    ]);
    seedShortRunToday($user);

    expect(nonNull(resolveClamp($user))['ceiling'])->toBe(ReadinessCeiling::EasyOnly);
});

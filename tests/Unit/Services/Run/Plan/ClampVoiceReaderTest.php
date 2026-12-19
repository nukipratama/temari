<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Plan\ClampVoiceReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-31 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function clampedAthlete(): User
{
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Interval,
        'clamped_km' => 6.0,
        'readiness_assessment' => [
            'ceiling' => 'moderate_ok',
            'reasons' => ['demanding_session_within_24h'],
            'inputs' => ['form_status' => null],
        ],
    ]);

    return $user;
}

it('reads the rule-based line for a clamped day without any stored row', function (): void {
    $user = clampedAthlete();

    expect(app(ClampVoiceReader::class)->clampVoiceFor($user, Carbon::today()))
        ->toBe('easy today, replacing interval because you had a demanding session within 24h.');
});

it('returns null when the day has no clamp', function (): void {
    expect(app(ClampVoiceReader::class)->clampVoiceFor(User::factory()->create(), Carbon::today()))->toBeNull();
});

it('reads the clamp from the readiness assessment its caller holds', function (): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->toDateString(), 'session_type' => SessionType::Interval]);
    $held = ['ceiling' => 'easy_only', 'reasons' => ['already_ran_today', 'running_ahead_of_plan'], 'inputs' => []];

    expect(app(ClampVoiceReader::class)->clampVoiceFor($user, Carbon::today(), $held))
        ->toBe("easy today, replacing interval because you already ran today and have run well past this week's plan.");
});

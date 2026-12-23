<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Models\AI\Analysis;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\AI\AnalysisType;
use App\Services\AI\BriefingFingerprint;
use App\Services\AI\ServedBy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-10-08 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function briefedDay(User $user, SessionType $type): PlannedSession
{
    return PlannedSession::factory()->for($user)->create(['date' => '2026-10-08', 'session_type' => $type]);
}

/** @param  array<string, mixed>  $attributes */
function writtenBriefing(User $user, array $attributes = []): Analysis
{
    return Analysis::factory()->done('easy run today.')->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-10-08',
        'served_by' => ServedBy::Llm,
        'content_fingerprint' => app(BriefingFingerprint::class)->forUser($user, Carbon::today()),
        ...$attributes,
    ]);
}

function briefingChanged(User $user): bool
{
    return app(BriefingFingerprint::class)->changed($user, Carbon::today());
}

it('has no fingerprint on a day no plan covers', function (): void {
    expect(app(BriefingFingerprint::class)->forUser(User::factory()->create(), Carbon::today()))->toBeNull();
});

it('moves with the day\'s session, and holds while it stays', function (): void {
    $user = User::factory()->create();
    $day = briefedDay($user, SessionType::Easy);
    writtenBriefing($user);

    expect(briefingChanged($user))->toBeFalse();

    $day->update(['session_type' => SessionType::Rest]);

    expect(briefingChanged($user))->toBeTrue();
});

it('leaves alone a briefing whose day the plan no longer covers', function (): void {
    $user = User::factory()->create();
    $day = briefedDay($user, SessionType::Easy);
    writtenBriefing($user);
    $day->delete();

    expect(briefingChanged($user))->toBeFalse();
});

it('leaves alone a briefing that was never stamped, is not written yet, or waits for the history replay', function (array $attributes): void {
    /** @var array<string, mixed> $attributes */
    $user = User::factory()->create();
    $day = briefedDay($user, SessionType::Easy);
    writtenBriefing($user, $attributes);
    $day->update(['session_type' => SessionType::Rest]);

    expect(briefingChanged($user))->toBeFalse();
})->with([
    'rule-based' => [['content_fingerprint' => null]],
    'rule-based over an earlier narration' => [['served_by' => ServedBy::RuleBased]],
    'queued' => [['status' => 'queued']],
    'early pass' => [['narrated_early_at' => '2026-10-08 00:01:00']],
]);

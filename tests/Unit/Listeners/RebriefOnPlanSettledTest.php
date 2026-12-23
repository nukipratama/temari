<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Events\PlanSettled;
use App\Jobs\AI\AnalyzeBriefingMascotVoiceJob;
use App\Listeners\RebriefOnPlanSettled;
use App\Models\AI\Analysis;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisType;
use App\Services\AI\BriefingFingerprint;
use App\Services\AI\ServedBy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-08 08:00:00');
    Bus::fake();
});
afterEach(fn () => Carbon::setTestNow());

function settlePlanAfterBriefing(User $user, SessionType $now): void
{
    $day = PlannedSession::factory()->for($user)->create(['date' => '2026-10-08', 'session_type' => SessionType::Easy]);
    Analysis::factory()->done('easy run today.')->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-10-08',
        'served_by' => ServedBy::Llm,
        'content_fingerprint' => app(BriefingFingerprint::class)->forUser($user, Carbon::today()),
    ]);
    $day->update(['session_type' => $now]);

    app(RebriefOnPlanSettled::class)->handle(new PlanSettled($user->id));
}

it('narrates the briefing again only when the plan moved today', function (SessionType $now, int $times): void {
    settlePlanAfterBriefing(User::factory()->create(), $now);

    Bus::assertDispatchedTimes(AnalyzeBriefingMascotVoiceJob::class, $times);
})->with([
    'moved' => [SessionType::Rest, 1],
    'same' => [SessionType::Easy, 0],
]);

it('meters the narration as ingest', function (): void {
    settlePlanAfterBriefing(User::factory()->create(), SessionType::Rest);

    Bus::assertDispatched(fn (AnalyzeBriefingMascotVoiceJob $job): bool => $job->origin === AnalysisOrigin::Ingest);
});

it('leaves the demo athlete alone', function (): void {
    settlePlanAfterBriefing(User::factory()->demo()->create(), SessionType::Rest);

    Bus::assertNotDispatched(AnalyzeBriefingMascotVoiceJob::class);
});

it('debounces per athlete', function (): void {
    expect(app(RebriefOnPlanSettled::class)->debounceId(new PlanSettled(7)))->toBe('7');
});

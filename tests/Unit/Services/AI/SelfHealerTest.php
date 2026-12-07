<?php

declare(strict_types=1);

use App\Actions\AI\RecentlyActiveUsers;
use App\Enums\IngestState;
use App\Jobs\AI\AnalyzeActivityJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\RunCard;
use App\Models\StravaConnection;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\AI\BackfillAgeGate;
use App\Services\AI\ChainResolver;
use App\Services\Run\Ingest\HydrationBacklog;
use App\Services\AI\RecapHydrationReadiness;
use App\Services\AI\SelfHealer;
use App\Services\AI\GatewayBudgetPause;
use App\Services\AI\StructuredChatCaller;
use App\Models\AI\TokenUsage;
use App\Services\Ops\MaintainerAlerter;
use Illuminate\Support\Facades\Log;
use OpenAI\Resources\Responses;
use OpenAI\Testing\ClientFake;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\TransporterException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use App\Actions\AI\RecordTokenUsageAction;
use App\Services\AI\Agent\AgentLoop;
use App\Services\AI\LlmClient;
use App\Services\AI\NarratedAnalysis;
use App\Services\AI\NarrationOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

// The resume sweep caps every chain at the latest fully-closed period
// (week_ending <= last-closed Sunday / discriminator <= last-closed month), so
// these tests are wall-clock dependent. Pin "now" to a fixed Wednesday whose
// last-closed week is 2026-06-14 and last-closed month is 2026-05.
beforeEach(function (): void {
    Carbon::setTestNow('2026-06-17');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<int, array<string, mixed>>  $captured
 */
function captureResumeRequests(array &$captured): AnalysisService
{
    /** @var AnalysisService&MockInterface $service */
    $service = Mockery::mock(AnalysisService::class);
    $service->shouldReceive('request')
        ->andReturnUsing(function (string $subjectOrType, int $subjectId, AnalysisType $type, ?string $discriminator = null, ?int $delaySeconds = null, bool $invalidate = false) use (&$captured): Analysis {
            $captured[] = ['subjectOrType' => $subjectOrType, 'subjectId' => $subjectId, 'type' => $type, 'discriminator' => $discriminator, 'delaySeconds' => $delaySeconds, 'invalidate' => $invalidate] + ['ruleBased' => false];

            return new Analysis();
        });
    // Per-activity chains advance through the group helper, not request().
    $service->shouldReceive('requestActivityGroup')
        ->andReturnUsing(function (Activity $activity, bool $invalidate = false, ?int $delaySeconds = null) use (&$captured): void {
            $captured[] = ['subjectOrType' => Activity::class, 'subjectId' => $activity->id, 'type' => AnalysisType::PostRunSpeech, 'discriminator' => null, 'delaySeconds' => $delaySeconds, 'invalidate' => $invalidate, 'ruleBased' => false];
        });
    $service->shouldReceive('requestRuleBased')
        ->andReturnUsing(function (string $subjectOrType, int $subjectId, AnalysisType $type, AnalysisOrigin $reason, ?string $discriminator = null) use (&$captured): Analysis {
            $captured[] = ['subjectOrType' => $subjectOrType, 'subjectId' => $subjectId, 'type' => $type, 'discriminator' => $discriminator] + ['invalidate' => null, 'ruleBased' => true, 'reason' => $reason];

            return new Analysis();
        });
    $service->shouldReceive('requestActivityGroupRuleBased')
        ->andReturnUsing(function (Activity $activity, AnalysisOrigin $reason) use (&$captured): void {
            $captured[] = ['subjectOrType' => Activity::class, 'subjectId' => $activity->id, 'type' => AnalysisType::PostRunSpeech, 'discriminator' => null, 'invalidate' => null, 'ruleBased' => true, 'reason' => $reason];
        });

    return $service;
}

/** A service mock that must never dispatch. */
function nonDispatchingResumeService(): AnalysisService
{
    /** @var AnalysisService&MockInterface $service */
    $service = Mockery::mock(AnalysisService::class);
    $service->shouldNotReceive('request');
    $service->shouldNotReceive('requestActivityGroup');

    return $service;
}

function selfHealer(AnalysisService $service, ?StructuredChatCaller $caller = null): SelfHealer
{
    return new SelfHealer($service, app(AnalysisRowState::class), new ChainResolver(), new BackfillAgeGate(), new RecapHydrationReadiness(new HydrationBacklog()), new RecentlyActiveUsers(), new HydrationBacklog(), app(GatewayBudgetPause::class), $caller ?? app(StructuredChatCaller::class));
}

/** A healer whose probe call $client answers, with the gateway budget pause tripped. */
function probingSelfHealer(ClientFake $client): SelfHealer
{
    app(GatewayBudgetPause::class)->trip();

    return selfHealer(nonDispatchingResumeService(), fakeStructuredCaller($client));
}

/** Seed an activity for $user dated $startDate whose post-run speech is Pending. */
function pendingActivityChainLink(User $user, string $startDate): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::parse($startDate)]);
    Analysis::factory()->create([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);

    return $activity;
}

it('re-kicks the earliest Pending weekly link per user with invalidate:false', function (): void {
    $user = User::factory()->create();
    $earliest = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-04-05', 'runs' => 3]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $earliest->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);
    // A later Pending week must NOT be the one resumed (earliest wins).
    $later = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-03', 'runs' => 4]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $later->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectOrType'])->toBe(WeeklySnapshot::class)
        ->and($captured[0]['subjectId'])->toBe($earliest->id)
        ->and($captured[0]['type'])->toBe(AnalysisType::WeeklyRecap)
        ->and($captured[0]['invalidate'])->toBeFalse();
});

it('fills a stalled weekly link older than the backfill depth cap rule-based instead of resuming it', function (): void {
    config()->set('ai.backfill_max_age_days', 365);
    $user = User::factory()->create();
    // 2025-01-05 is well over 365 days before the pinned "now" (2026-06-17).
    $tooOld = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2025-01-05', 'runs' => 2]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $tooOld->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectId'])->toBe($tooOld->id)
        ->and($captured[0]['ruleBased'])->toBeTrue()
        ->and($captured[0]['reason'])->toBe(AnalysisOrigin::History);
});

/** A just-connected athlete whose week past the backfill depth cap still holds a summary-only run. */
function stalledTooOldWeekStillHydrating(): Activity
{
    config()->set('ai.backfill_max_age_days', 365);
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create(['created_at' => Carbon::now()->subHour()]);
    $week = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2025-01-05', 'runs' => 2]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $week->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);
    $activity = Activity::factory()->for($user)->summaryOnly()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::parse('2025-01-02 06:00:00')]);

    return $activity;
}

it('leaves a stalled weekly link past the depth cap Pending while its week still hydrates', function (): void {
    stalledTooOldWeekStillHydrating();

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(0)
        ->and($captured)->toBeEmpty();
});

it('fills that stalled weekly link rule-based once its week has hydrated', function (): void {
    $activity = stalledTooOldWeekStillHydrating();
    $activity->update(['ingest_state' => IngestState::Detailed]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1)
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]['type'])->toBe(AnalysisType::WeeklyRecap)
        ->and($captured[0]['ruleBased'])->toBeTrue();
});

it('skips a demo user so the resume net never auto-bills its weekly LLM', function (): void {
    $demo = User::factory()->demo()->create();
    $snap = WeeklySnapshot::factory()->for($demo)->create(['week_ending' => '2026-05-03', 'runs' => 3]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $snap->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('re-kicks the earliest Pending monthly link per user with invalidate:false', function (): void {
    $user = User::factory()->create();
    Analysis::factory()->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-03',
        'status' => AnalysisStatus::Pending,
    ]);
    Analysis::factory()->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-05',
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectOrType'])->toBe(AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE)
        ->and($captured[0]['subjectId'])->toBe($user->id)
        ->and($captured[0]['type'])->toBe(AnalysisType::MonthlyRecap)
        ->and($captured[0]['discriminator'])->toBe('2026-03')
        ->and($captured[0]['invalidate'])->toBeFalse();
});

it('fills a stalled monthly link older than the backfill depth cap rule-based instead of resuming it', function (): void {
    config()->set('ai.backfill_max_age_days', 365);
    $user = User::factory()->create();
    // 2025-01 is well over 365 days before the pinned "now" (2026-06-17).
    Analysis::factory()->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2025-01',
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectId'])->toBe($user->id)
        ->and($captured[0]['discriminator'])->toBe('2025-01')
        ->and($captured[0]['ruleBased'])->toBeTrue();
});

function stalledRecapsForAthleteConnectedAt(string $connectedAt): User
{
    config()->set('ai.backfill_max_age_days', 84);
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create(['created_at' => Carbon::parse($connectedAt)]);
    $week = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-06-14', 'runs' => 3]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $week->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);
    Analysis::factory()->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-05',
        'status' => AnalysisStatus::Pending,
    ]);

    return $user;
}

it('fills a stalled pre-connect week and month inside the age cutoff rule-based, never through the LLM', function (): void {
    stalledRecapsForAthleteConnectedAt('2026-06-16 08:00:00');

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2)
        ->and($captured)->toHaveCount(2)
        ->and(array_column($captured, 'ruleBased'))->each->toBeTrue()
        ->and(array_column($captured, 'type'))->toEqualCanonicalizing([AnalysisType::WeeklyRecap, AnalysisType::MonthlyRecap]);
});

it('holds a stalled pre-connect month whose own runs are still hydrating', function (): void {
    $user = stalledRecapsForAthleteConnectedAt('2026-06-16 08:00:00');
    $run = Activity::factory()->for($user)->summaryOnly()->create();
    ActivityDetail::factory()->for($run)->create(['start_date_local' => Carbon::parse('2026-05-20 06:00:00')]);

    $captured = [];
    selfHealer(captureResumeRequests($captured))->run();

    expect(array_column($captured, 'type'))->not->toContain(AnalysisType::MonthlyRecap);
});

it('still resumes a stalled week and month that closed after connecting through the LLM', function (): void {
    stalledRecapsForAthleteConnectedAt('2026-04-20 08:00:00');

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2)
        ->and($captured)->toHaveCount(2)
        ->and(array_column($captured, 'ruleBased'))->each->toBeFalse();
});

it('resumes both weekly and monthly chains in one sweep', function (): void {
    $user = User::factory()->create();
    $snap = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-03', 'runs' => 3]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $snap->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);
    Analysis::factory()->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-04',
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2);

    expect(array_column($captured, 'type'))
        ->toContain(AnalysisType::WeeklyRecap)
        ->toContain(AnalysisType::MonthlyRecap);
});

it('spaces successive weekly resumes across users within one sweep', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    foreach ([$userA, $userB] as $user) {
        $snap = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-03', 'runs' => 3]);
        Analysis::factory()->create([
            'subject_type' => WeeklySnapshot::class,
            'subject_id' => $snap->id,
            'analysis_type' => AnalysisType::WeeklyRecap,
            'discriminator' => null,
            'status' => AnalysisStatus::Pending,
        ]);
    }

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2);

    expect(array_column($captured, 'delaySeconds'))->toEqualCanonicalizing([0, 5]);
});

it('spaces successive monthly resumes across users within one sweep', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    foreach ([$userA, $userB] as $user) {
        Analysis::factory()->create([
            'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
            'subject_id' => $user->id,
            'analysis_type' => AnalysisType::MonthlyRecap,
            'discriminator' => '2026-04',
            'status' => AnalysisStatus::Pending,
        ]);
    }

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2);

    expect(array_column($captured, 'delaySeconds'))->toEqualCanonicalizing([0, 5]);
});

it('re-kicks the earliest Pending per-activity group per user', function (): void {
    $user = User::factory()->create();
    $earliest = pendingActivityChainLink($user, '2026-05-01 06:00:00');
    // A later Pending run must NOT be the one resumed (earliest wins).
    pendingActivityChainLink($user, '2026-05-10 06:00:00');

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectOrType'])->toBe(Activity::class)
        ->and($captured[0]['subjectId'])->toBe($earliest->id)
        ->and($captured[0]['invalidate'])->toBeFalse();
});

it('spaces successive per-activity resumes across users within one sweep', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    pendingActivityChainLink($userA, '2026-05-01 06:00:00');
    pendingActivityChainLink($userB, '2026-05-01 06:00:00');

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2);

    expect(array_column($captured, 'delaySeconds'))->toEqualCanonicalizing([0, 5]);
});

it('fills a stalled per-activity link older than the backfill depth cap rule-based instead of resuming it', function (): void {
    config()->set('ai.backfill_max_age_days', 365);
    $user = User::factory()->create();
    // Well over 365 days before the pinned "now" (2026-06-17).
    $tooOld = pendingActivityChainLink($user, '2025-01-01 06:00:00');

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectId'])->toBe($tooOld->id)
        ->and($captured[0]['ruleBased'])->toBeTrue();
});

it('resumes or fills a stalled run through its speech alone, minting no run insight row', function (string $startDate, bool $dispatched): void {
    config()->set('ai.backfill_max_age_days', 365);
    config()->set('llm.uri', 'https://x.openai.azure.com/x');
    config()->set('llm.api_key', 'fake');
    Bus::fake();
    $user = User::factory()->create(['last_seen_at' => Carbon::now()]);
    $run = pendingActivityChainLink($user, $startDate);

    expect(selfHealer(app(AnalysisService::class))->run())->toBe(1)
        ->and(Analysis::query()->where('subject_type', Activity::class)->where('subject_id', $run->id)->pluck('analysis_type')->all())
        ->toBe([AnalysisType::PostRunSpeech]);
    $dispatched
        ? Bus::assertDispatched(fn (AnalyzeActivityJob $job): bool => $job->subjectId === $run->id)
        : Bus::assertNotDispatched(AnalyzeActivityJob::class);
})->with([
    'a recent run resumes through the LLM' => ['2026-06-01 06:00:00', true],
    'a run past the depth cap is filled rule-based' => ['2025-01-01 06:00:00', false],
]);

it('re-kicks the earliest stalled CardFlavor per user with invalidate:false', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $card = RunCard::factory()->for($activity)->create();
    Analysis::factory()->create([
        'subject_type' => RunCard::class,
        'subject_id' => $card->id,
        'analysis_type' => AnalysisType::CardFlavor,
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectOrType'])->toBe(RunCard::class)
        ->and($captured[0]['subjectId'])->toBe($card->id)
        ->and($captured[0]['type'])->toBe(AnalysisType::CardFlavor)
        ->and($captured[0]['invalidate'])->toBeFalse();
});

it('batches multiple stalled CardFlavor rows per user, capped at the drain batch', function (): void {
    $user = User::factory()->create();
    // 12 stalled cards; the non-cascading drain batch is 10.
    for ($i = 0; $i < 12; $i++) {
        $activity = Activity::factory()->for($user)->create();
        $card = RunCard::factory()->for($activity)->create();
        Analysis::factory()->create([
            'subject_type' => RunCard::class,
            'subject_id' => $card->id,
            'analysis_type' => AnalysisType::CardFlavor,
            'status' => AnalysisStatus::Pending,
        ]);
    }

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(10);

    expect($captured)->toHaveCount(10)
        ->and(collect($captured)->pluck('type')->unique()->all())->toBe([AnalysisType::CardFlavor])
        ->and(array_column($captured, 'delaySeconds'))->toEqualCanonicalizing(range(0, 45, 5));
});

it('leaves Done links alone (nothing stalled to resume)', function (): void {
    $user = User::factory()->create();
    $snap = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-03', 'runs' => 3]);
    Analysis::factory()->done('already narrated')->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $snap->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
    ]);
    Analysis::factory()->done('month narrated')->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-04',
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('recovers a Failed weekly link (not only Pending)', function (): void {
    $user = User::factory()->create();
    $snap = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-31', 'runs' => 3]);
    Analysis::factory()->failed()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $snap->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectId'])->toBe($snap->id)
        ->and($captured[0]['type'])->toBe(AnalysisType::WeeklyRecap)
        ->and($captured[0]['invalidate'])->toBeFalse();
});

it('does not resume a Failed link that has burned its retry budget (dead-lettered)', function (): void {
    $user = User::factory()->create();
    $snap = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-05-31', 'runs' => 3]);
    Analysis::factory()->failed()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $snap->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'attempts' => Analysis::MAX_SELF_HEAL_ATTEMPTS,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('recovers a Failed monthly link', function (): void {
    $user = User::factory()->create();
    Analysis::factory()->failed()->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-05',
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['type'])->toBe(AnalysisType::MonthlyRecap)
        ->and($captured[0]['discriminator'])->toBe('2026-05');
});

it('skips the still-open current week (never narrates it early)', function (): void {
    // now = 2026-06-17: current week ends 2026-06-21 (> last closed 2026-06-14).
    $user = User::factory()->create();
    $open = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-06-21', 'runs' => 2]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $open->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('skips the still-open current month', function (): void {
    // now = 2026-06-17: current month 2026-06 (> last closed 2026-05).
    $user = User::factory()->create();
    Analysis::factory()->create([
        'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::MonthlyRecap,
        'discriminator' => '2026-06',
        'status' => AnalysisStatus::Pending,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('re-kicks the earliest stalled briefing suggestion per user with invalidate:false', function (): void {
    $user = User::factory()->create();
    $earliest = Analysis::factory()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-05-18',
        'status' => AnalysisStatus::Pending,
    ]);
    // A later Pending briefing day must NOT be the one resumed (earliest wins).
    Analysis::factory()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-06-01',
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectOrType'])->toBe(AnalysisType::BRIEFING_SUBJECT_TYPE)
        ->and($captured[0]['subjectId'])->toBe($user->id)
        ->and($captured[0]['type'])->toBe(AnalysisType::BriefingMascotVoice)
        ->and($captured[0]['discriminator'])->toBe($earliest->discriminator)
        ->and($captured[0]['invalidate'])->toBeFalse();
});

it('passes over a stalled briefing parked on a skipped day and resumes the later one', function (): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => '2026-05-18', 'skipped' => true]);
    foreach (['2026-05-18', '2026-06-01'] as $day) {
        Analysis::factory()->create([
            'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
            'subject_id' => $user->id,
            'analysis_type' => AnalysisType::BriefingMascotVoice,
            'discriminator' => $day,
            'status' => AnalysisStatus::Pending,
        ]);
    }

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1)
        ->and(array_column($captured, 'discriminator'))->toBe(['2026-06-01']);
});

it('skips a demo user for the briefing suggestion so the resume net never auto-bills it', function (): void {
    $demo = User::factory()->demo()->create();
    Analysis::factory()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $demo->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-05-18',
        'status' => AnalysisStatus::Pending,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('re-kicks the earliest stalled single-row block per user with invalidate:false', function (Closure $subject, AnalysisStatus $status, int $attempts): void {
    $user = User::factory()->create();
    [$subjectType, $subjectId, $type, $discriminator] = $subject($user);
    Analysis::factory()->create([
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'analysis_type' => $type,
        'discriminator' => $discriminator,
        'status' => $status,
        'attempts' => $attempts,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['subjectOrType'])->toBe($subjectType)
        ->and($captured[0]['subjectId'])->toBe($subjectId)
        ->and($captured[0]['type'])->toBe($type)
        ->and($captured[0]['discriminator'])->toBe($discriminator)
        ->and($captured[0]['invalidate'])->toBeFalse();
})->with([
    'BriefingMascotVoice' => [fn (User $user): array => [AnalysisType::BRIEFING_SUBJECT_TYPE, $user->id, AnalysisType::BriefingMascotVoice, '2026-05-18']],
    'ProfileVoice' => [fn (User $user): array => [AnalysisType::PROFILE_VOICE_SUBJECT_TYPE, $user->id, AnalysisType::ProfileVoice, '2026-W21']],
    'PlanClampVoice' => [fn (User $user): array => [AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE, $user->id, AnalysisType::PlanClampVoice, '2026-06-17']],
])->with([
    'Pending' => [AnalysisStatus::Pending, 0],
    'Failed under budget' => [AnalysisStatus::Failed, 1],
]);

it('retires an earlier day\'s pending plan clamp voice rule-based instead of resuming it', function (bool $active): void {
    $user = User::factory()->create(['last_seen_at' => $active ? now() : null]);
    Analysis::factory()->create([
        'subject_type' => AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::PlanClampVoice,
        'discriminator' => '2026-06-16',
        'status' => AnalysisStatus::Pending,
    ]);
    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1)
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]['ruleBased'])->toBeTrue()
        ->and($captured[0]['reason'] ?? null)->toBe(AnalysisOrigin::History)
        ->and($captured[0]['subjectOrType'])->toBe(AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE)
        ->and($captured[0]['subjectId'])->toBe($user->id)
        ->and($captured[0]['discriminator'])->toBe('2026-06-16');
})->with(['an active athlete' => true, 'an athlete away from the app' => false]);

it('fills a past day\'s plan clamp voice so it no longer reads as pending', function (): void {
    $user = User::factory()->create();
    $row = Analysis::factory()->create([
        'subject_type' => AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::PlanClampVoice,
        'discriminator' => '2026-06-16',
        'status' => AnalysisStatus::Pending,
    ]);

    app(SelfHealer::class)->run();

    expect(nonNull($row->fresh())->status)->toBe(AnalysisStatus::Done);
});

it('skips a demo user for the plan clamp voice so the resume net never auto-bills it', function (): void {
    $demo = User::factory()->demo()->create();
    Analysis::factory()->create([
        'subject_type' => AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE,
        'subject_id' => $demo->id,
        'analysis_type' => AnalysisType::PlanClampVoice,
        'discriminator' => '2026-06-17',
        'status' => AnalysisStatus::Pending,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('spaces successive single-row-type resumes across users within one sweep', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    foreach ([$userA, $userB] as $user) {
        Analysis::factory()->create([
            'subject_type' => AnalysisType::PROFILE_VOICE_SUBJECT_TYPE,
            'subject_id' => $user->id,
            'analysis_type' => AnalysisType::ProfileVoice,
            'discriminator' => '2026-W21',
            'status' => AnalysisStatus::Pending,
        ]);
    }

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2);

    expect(array_column($captured, 'delaySeconds'))->toEqualCanonicalizing([0, 5]);
});

it('skips a demo user for a single-row type so the resume net never auto-bills it', function (): void {
    $demo = User::factory()->demo()->create();
    Analysis::factory()->create([
        'subject_type' => AnalysisType::PROFILE_VOICE_SUBJECT_TYPE,
        'subject_id' => $demo->id,
        'analysis_type' => AnalysisType::ProfileVoice,
        'discriminator' => '2026-W21',
        'status' => AnalysisStatus::Pending,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('never resumes a stalled block of an athlete away from the app', function (Closure $stage): void {
    $away = User::factory()->create(['last_seen_at' => Carbon::today()->subDays(8)]);
    $stage($away);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
})->with([
    'per-activity group' => [function (User $user): void {
        pendingActivityChainLink($user, '2026-06-15 06:00:00');
    }],
    'card flavor' => [function (User $user): void {
        $card = RunCard::factory()->for(Activity::factory()->for($user))->create();
        Analysis::factory()->create([
            'subject_type' => RunCard::class,
            'subject_id' => $card->id,
            'analysis_type' => AnalysisType::CardFlavor,
            'status' => AnalysisStatus::Pending,
        ]);
    }],
    'weekly recap' => [function (User $user): void {
        $snapshot = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-06-14', 'runs' => 3]);
        Analysis::factory()->create([
            'subject_type' => WeeklySnapshot::class,
            'subject_id' => $snapshot->id,
            'analysis_type' => AnalysisType::WeeklyRecap,
            'discriminator' => null,
            'status' => AnalysisStatus::Pending,
        ]);
    }],
    'monthly recap' => [function (User $user): void {
        Analysis::factory()->create([
            'subject_type' => AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE,
            'subject_id' => $user->id,
            'analysis_type' => AnalysisType::MonthlyRecap,
            'discriminator' => '2026-05',
            'status' => AnalysisStatus::Pending,
        ]);
    }],
    'profile voice' => [function (User $user): void {
        Analysis::factory()->create([
            'subject_type' => AnalysisType::PROFILE_VOICE_SUBJECT_TYPE,
            'subject_id' => $user->id,
            'analysis_type' => AnalysisType::ProfileVoice,
            'discriminator' => '2026-W24',
            'status' => AnalysisStatus::Pending,
        ]);
    }],
    'plan clamp voice' => [function (User $user): void {
        Analysis::factory()->create([
            'subject_type' => AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE,
            'subject_id' => $user->id,
            'analysis_type' => AnalysisType::PlanClampVoice,
            'discriminator' => '2026-06-17',
            'status' => AnalysisStatus::Pending,
        ]);
    }],
]);

it('sweeps past a retired-type row left in flight instead of dying on the enum cast', function (): void {
    $user = User::factory()->create();
    DB::table('ai_analyses')->insert([
        'subject_type' => 'trend_caption_user_day',
        'subject_id' => $user->id,
        'analysis_type' => 'trend_caption',
        'discriminator' => '2026-05-18',
        'status' => AnalysisStatus::Queued->value,
        'attempts' => 0,
        'queued_at' => Carbon::now()->subDay(),
        'created_at' => Carbon::now()->subDay(),
        'updated_at' => Carbon::now()->subDay(),
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);

    expect(DB::table('ai_analyses')->where('analysis_type', 'trend_caption')->value('status'))
        ->toBe(AnalysisStatus::Queued->value);
});

/**
 * `plan_week_voice` was never swept by any family (no plan-family sweep exists):
 * a leftover row stays untouched rather than crashing the enum cast, same as
 * any other retired type.
 */
it('sweeps past a leftover plan_week_voice row in flight instead of dying on the enum cast', function (): void {
    $user = User::factory()->create();
    $adaptation = PlanAdaptation::factory()->for($user)->create();
    DB::table('ai_analyses')->insert([
        'subject_type' => PlanAdaptation::class,
        'subject_id' => $adaptation->id,
        'analysis_type' => 'plan_week_voice',
        'discriminator' => null,
        'status' => AnalysisStatus::Queued->value,
        'attempts' => 0,
        'queued_at' => Carbon::now()->subDay(),
        'created_at' => Carbon::now()->subDay(),
        'updated_at' => Carbon::now()->subDay(),
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);

    expect(DB::table('ai_analyses')->where('analysis_type', 'plan_week_voice')->value('status'))
        ->toBe(AnalysisStatus::Queued->value);
});

/**
 * The hourly pickup for a week KickoffWeeklyRecaps deferred: the recap row is
 * already staged Pending by the ingest cascade, so the sweep is what re-offers
 * it once hydration lands. Monday 2026-06-15, inside the week ending
 * 2026-06-14's 48-hour hydration grace.
 */
function stalledWeekWithUnhydratedRun(User $user): Activity
{
    Carbon::setTestNow('2026-06-15 06:00:00');

    $week = WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-06-14', 'runs' => 3]);
    Analysis::factory()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => $week->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
        'status' => AnalysisStatus::Pending,
    ]);

    $activity = Activity::factory()->for($user)->summaryOnly()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::parse('2026-06-11')]);

    return $activity;
}

it('does not resume a weekly link whose week is still hydrating', function (): void {
    $activity = stalledWeekWithUnhydratedRun(User::factory()->create());

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(0)
        ->and($captured)->toBeEmpty()
        ->and(nonNull($activity->fresh())->ingest_state)->toBe(IngestState::Summary);
});

it('resumes that weekly link on the first sweep after hydration finishes', function (): void {
    $activity = stalledWeekWithUnhydratedRun(User::factory()->create());
    $activity->update(['ingest_state' => IngestState::Detailed]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1)
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]['type'])->toBe(AnalysisType::WeeklyRecap);
});

/** A user who connected Strava an hour ago with one older run still summary-only. */
function athleteMidBackfill(string $olderRunDate): User
{
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create(['created_at' => Carbon::now()->subHour()]);
    $older = Activity::factory()->for($user)->summaryOnly()->create();
    ActivityDetail::factory()->for($older)->create(['start_date_local' => Carbon::parse($olderRunDate)]);

    return $user;
}

it('holds a per-activity group while older history within past-you reach still hydrates', function (): void {
    $user = athleteMidBackfill('2025-11-26 06:00:00');
    pendingActivityChainLink($user, '2026-06-15 06:00:00');

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('releases the held per-activity group once the grace window after connecting has passed', function (): void {
    $user = athleteMidBackfill('2025-11-26 06:00:00');
    $link = pendingActivityChainLink($user, '2026-06-15 06:00:00');
    Carbon::setTestNow(Carbon::now()->addHours(49));

    $captured = [];
    selfHealer(captureResumeRequests($captured))->run();

    expect(array_column($captured, 'subjectId'))->toContain($link->id);
});

it('holds a stalled card flavor while older history within past-you reach still hydrates', function (): void {
    $user = athleteMidBackfill('2025-11-26 06:00:00');
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => Carbon::parse('2026-06-15 06:00:00')]);
    $card = RunCard::factory()->for($activity)->create();
    Analysis::factory()->create([
        'subject_type' => RunCard::class,
        'subject_id' => $card->id,
        'analysis_type' => AnalysisType::CardFlavor,
        'status' => AnalysisStatus::Pending,
    ]);

    expect(selfHealer(nonDispatchingResumeService())->run())->toBe(0);
});

it('resumes a stalled daily-briefing row even while a run within past-you reach still awaits hydration', function (): void {
    // BriefingMascotVoice/ProfileVoice narrate right away during the early
    // pass, so self-heal resuming a stalled row never waits on hydration.
    $user = athleteMidBackfill('2025-11-26 06:00:00');
    Analysis::factory()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-06-17',
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(1);
    expect($captured)->toHaveCount(1)
        ->and($captured[0]['type'])->toBe(AnalysisType::BriefingMascotVoice);
});

it('resumes a stalled profile-voice row even while any run of the backlog awaits hydration, outside past-you reach', function (): void {
    $user = athleteMidBackfill('2022-01-01 06:00:00');
    Analysis::factory()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-06-17',
        'status' => AnalysisStatus::Pending,
    ]);
    Analysis::factory()->create([
        'subject_type' => AnalysisType::PROFILE_VOICE_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::ProfileVoice,
        'discriminator' => '2026-W25',
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2);
    expect(array_column($captured, 'type'))->toEqualCanonicalizing([AnalysisType::BriefingMascotVoice, AnalysisType::ProfileVoice]);
});

/** @param array<string, mixed> $attributes */
function failedPlanClampVoice(User $user, string $day, string $failedAt, array $attributes = []): Analysis
{
    return Analysis::factory()->create([
        'subject_type' => AnalysisType::PlanClampVoice->subjectType(),
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::PlanClampVoice,
        'discriminator' => $day,
        'status' => AnalysisStatus::Failed,
        'attempts' => Analysis::MAX_SELF_HEAL_ATTEMPTS,
        'updated_at' => Carbon::parse($failedAt),
        ...$attributes,
    ]);
}

it('re-arms every active athlete block that failed since an hour before the pause began, one attempt short of the limit', function (): void {
    $user = User::factory()->create(['last_seen_at' => Carbon::now()]);
    $deadLettered = failedPlanClampVoice($user, '2026-06-16', '2026-06-17 07:30:00');
    $underBudget = failedPlanClampVoice($user, '2026-06-17', '2026-06-17 09:00:00', ['attempts' => 1]);
    $tooEarly = failedPlanClampVoice($user, '2026-06-15', '2026-06-17 06:59:00');
    $done = failedPlanClampVoice($user, '2026-06-14', '2026-06-17 09:00:00', ['status' => AnalysisStatus::Done]);
    $demo = failedPlanClampVoice(User::factory()->demo()->create(), '2026-06-16', '2026-06-17 09:00:00');
    $away = failedPlanClampVoice(User::factory()->create(['last_seen_at' => Carbon::today()->subDays(8)]), '2026-06-16', '2026-06-17 09:00:00');

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->retryFailedDuringPause(Carbon::parse('2026-06-17 08:00:00')))->toBe(2)
        ->and(array_column($captured, 'discriminator'))->toEqualCanonicalizing(['2026-06-16', '2026-06-17'])
        ->and(array_column($captured, 'invalidate'))->toBe([false, false])
        ->and(array_column($captured, 'delaySeconds'))->toBe([0, 5])
        ->and(nonNull($deadLettered->fresh())->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS - 1)
        ->and(nonNull($underBudget->fresh())->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS - 1)
        ->and(nonNull($tooEarly->fresh())->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and(nonNull($done->fresh())->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and(nonNull($demo->fresh())->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and(nonNull($away->fresh())->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS);
});

it('leaves a run insight row that failed during the pause as it is', function (): void {
    $user = User::factory()->create(['last_seen_at' => Carbon::now()]);
    $activity = Activity::factory()->for($user)->analyzed()->create();
    $insight = Analysis::factory()->create([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => AnalysisType::RunInsight,
        'discriminator' => null,
        'status' => AnalysisStatus::Failed,
        'attempts' => Analysis::MAX_SELF_HEAL_ATTEMPTS,
        'updated_at' => Carbon::parse('2026-06-17 09:00:00'),
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->retryFailedDuringPause(Carbon::parse('2026-06-17 08:00:00')))->toBe(0)
        ->and($captured)->toBe([])
        ->and(nonNull($insight->fresh())->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS);
});

it('resumes both a briefing and a profile-voice row for a long-connected athlete despite a stuck old backlog entry', function (): void {
    $user = User::factory()->create();
    // Connected well past the hydration grace window (default 48h).
    StravaConnection::factory()->for($user)->create(['created_at' => Carbon::parse('2026-01-01 00:00:00')]);
    $stuck = Activity::factory()->for($user)->summaryOnly()->create();
    ActivityDetail::factory()->for($stuck)->create(['start_date_local' => Carbon::parse('2025-12-01 06:00:00')]);
    Analysis::factory()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-06-17',
        'status' => AnalysisStatus::Pending,
    ]);
    Analysis::factory()->create([
        'subject_type' => AnalysisType::PROFILE_VOICE_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::ProfileVoice,
        'discriminator' => '2026-W25',
        'status' => AnalysisStatus::Pending,
    ]);

    $captured = [];

    expect(selfHealer(captureResumeRequests($captured))->run())->toBe(2);
    expect(array_column($captured, 'type'))->toEqualCanonicalizing([AnalysisType::BriefingMascotVoice, AnalysisType::ProfileVoice]);
});

// ── gateway budget probe ──────────────────────────────────────────────

it('lifts the gateway budget pause when the probe is answered, metering the probe at its reported cost', function (): void {
    $log = Log::spy();
    $healer = probingSelfHealer(new ClientFake([fakeLlmResponse('{"ok":"yes"}', reportedCost: '0.00002')]));

    expect($healer->probeGatewayBudget())->toBeTrue()
        ->and(app(GatewayBudgetPause::class)->isTripped())->toBeFalse();

    $usage = nonNull(TokenUsage::query()->sole());
    expect($usage->kind)->toBe('budget_probe')
        ->and($usage->cost_usd)->toBe(0.00002)
        ->and($usage->user_id)->toBeNull();
    $log->shouldHaveReceived('info')->with('ai.gateway_budget_resumed', Mockery::any());
});

it('sends the probe on the fast tier', function (): void {
    $client = new ClientFake([fakeLlmResponse('{"ok":"yes"}')]);
    app(GatewayBudgetPause::class)->trip();
    $healer = selfHealer(nonDispatchingResumeService(), tierRoutedCaller($client));

    $healer->probeGatewayBudget();

    $client->assertSent(Responses::class, fn (string $method, array $parameters): bool => $parameters['model'] === 'fast');
});

it('sends the probe as one small structured call', function (): void {
    $client = new ClientFake([fakeLlmResponse('{"ok":"yes"}')]);
    $healer = probingSelfHealer($client);

    $healer->probeGatewayBudget();

    $client->assertSent(Responses::class, function (string $method, array $parameters): bool {
        $schema = data_get($parameters, 'text.format.schema');

        return $method === 'create'
            && $parameters['max_output_tokens'] === 16
            && is_array($schema)
            && $schema['required'] === ['ok'];
    });
});

it('stays tripped without a second alert when tokengate refuses the probe too', function (): void {
    /** @var MaintainerAlerter&MockInterface $alerter */
    $alerter = Mockery::mock(MaintainerAlerter::class);
    $alerter->shouldNotReceive('gatewayBudgetSpent');
    app()->instance(MaintainerAlerter::class, $alerter);
    $trippedAt = Carbon::now()->toIso8601String();
    $healer = probingSelfHealer(new ClientFake([gatewayBudgetRefusal()]));

    Carbon::setTestNow(Carbon::now()->addHour());

    expect($healer->probeGatewayBudget())->toBeFalse()
        ->and(app(GatewayBudgetPause::class)->trippedAt())->toBe($trippedAt);
});

it('lifts the pause on any probe outcome but a refusal, since tokengate let the call past its budget check', function (Closure $answer, string $reason): void {
    $log = Log::spy();
    $healer = probingSelfHealer(new ClientFake([$answer()]));

    expect($healer->probeGatewayBudget())->toBeTrue()
        ->and(app(GatewayBudgetPause::class)->isTripped())->toBeFalse();
    $log->shouldHaveReceived('info')->with('ai.gateway_budget_resumed', Mockery::on(
        fn (array $context): bool => str_contains((string) $context['probe_failure'], $reason),
    ));
})->with([
    'an answer that will not decode' => [fn () => fakeLlmResponse('not json'), 'non-JSON'],
    'a rate limit' => [fn () => new ErrorException(['message' => 'slow down', 'type' => 'rate_limit_exceeded'], new Psr7Response(429)), 'slow down'],
    'a server error' => [fn () => new ErrorException(['message' => 'bad gateway', 'type' => 'server_error'], new Psr7Response(502)), 'bad gateway'],
    'a config or auth failure' => [fn () => new ErrorException(['message' => 'unauthorized', 'type' => 'invalid_api_key'], new Psr7Response(401)), 'unauthorized'],
]);

it('stays tripped when the probe never reaches tokengate, since no answer proves the budget is back', function (): void {
    $log = Log::spy();
    $unreachable = new TransporterException(new ConnectException('Connection refused', new Psr7Request('POST', '/openai/v1/responses')));
    $healer = probingSelfHealer(new ClientFake([$unreachable]));

    expect($healer->probeGatewayBudget())->toBeFalse()
        ->and(app(GatewayBudgetPause::class)->isTripped())->toBeTrue();
    $log->shouldHaveReceived('warning')->with('ai.gateway_budget_probe_unreachable', Mockery::any());
    $log->shouldNotHaveReceived('info', ['ai.gateway_budget_resumed', Mockery::any()]);
});

/** A healer whose probe goes through openai-php's own HTTP transporter, answered by $answer, with the pause tripped. */
function probingSelfHealerOverHttp(Psr7Response|Throwable $answer): SelfHealer
{
    app(GatewayBudgetPause::class)->trip();
    $client = OpenAI::factory()
        ->withBaseUri('https://gateway.test/openai/v1')
        ->withHttpClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([$answer]))]))
        ->make();
    /** @var LlmClient&MockInterface $llm */
    $llm = Mockery::mock(LlmClient::class);
    $llm->shouldReceive('client')->andReturn($client);
    $llm->shouldReceive('deploymentFor')->andReturn('gpt-test');

    return selfHealer(nonDispatchingResumeService(), new StructuredChatCaller(
        $llm,
        app(RecordTokenUsageAction::class),
        app(AgentLoop::class, ['llm' => $llm]),
        app(NarrationOrigin::class),
        app(NarratedAnalysis::class),
    ));
}

it('reads the probe outcome off the real transporter, lifting only on an answer that is not a refusal', function (Closure $answer, bool $lifts): void {
    $healer = probingSelfHealerOverHttp($answer());

    expect($healer->probeGatewayBudget())->toBe($lifts)
        ->and(app(GatewayBudgetPause::class)->isTripped())->toBe(! $lifts);
})->with([
    'connection refused' => [fn () => new ConnectException('Connection refused', new Psr7Request('POST', '/openai/v1/responses')), false],
    'a budget refusal' => [fn () => new Psr7Response(422, ['Content-Type' => 'application/json'], '{"error":{"message":"Budget has been exceeded!","type":"budget_exceeded","param":null,"code":"422"}}'), false],
    'a 408 with a JSON error' => [fn () => new Psr7Response(408, ['Content-Type' => 'application/json'], '{"error":{"message":"Request timed out","type":"timeout","param":null,"code":"408"}}'), true],
    'a 408 with an HTML body' => [fn () => new Psr7Response(408, ['Content-Type' => 'text/html'], '<html>408 Request Timeout</html>'), true],
    'a 504 with an HTML body' => [fn () => new Psr7Response(504, ['Content-Type' => 'text/html'], '<html>504 Gateway Timeout</html>'), true],
]);

it('logs no probe failure when the probe is answered cleanly', function (): void {
    $log = Log::spy();
    $healer = probingSelfHealer(new ClientFake([fakeLlmResponse('{"ok":"yes"}')]));

    $healer->probeGatewayBudget();

    $log->shouldHaveReceived('info')->with('ai.gateway_budget_resumed', Mockery::on(
        fn (array $context): bool => $context['probe_failure'] === null,
    ));
});

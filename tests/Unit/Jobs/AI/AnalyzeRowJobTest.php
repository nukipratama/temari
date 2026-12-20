<?php

declare(strict_types=1);

use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\GatewayBudgetExceededException;
use App\Exceptions\AI\ObsoleteAnalysisException;
use App\Exceptions\AI\TransientUpstreamException;
use App\Exceptions\AI\UnavailableException;
use App\Jobs\AI\AnalyzeRowJob;
use App\Models\AI\Analysis;
use App\Models\AI\ContentFilterEvent;
use App\Models\AI\TokenUsage;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\AI\CostCeilingLedger;
use App\Services\AI\NarratedAnalysis;
use App\Services\AI\RuleBased\RuleBasedNarrationFiller;
use App\Services\AI\ServedBy;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

// Named subclasses live in a *Test.php file would trip the
// `Tests\ => ./tests` PSR-4 rule and trigger composer warnings. Anonymous
// classes don't, and the test never refers to them by name.
function fakeSuccessRowJob(int $id): AnalyzeRowJob
{
    return new class ($id) extends AnalyzeRowJob {
        protected function generateContent(Analysis $row): string
        {
            return 'generated';
        }
    };
}

function fakeUnavailableRowJob(int $id): AnalyzeRowJob
{
    return new class ($id) extends AnalyzeRowJob {
        protected function generateContent(Analysis $row): string
        {
            throw new UnavailableException('upstream down');
        }
    };
}

function fakeObsoleteRowJob(int $id): AnalyzeRowJob
{
    return new class ($id) extends AnalyzeRowJob {
        protected function generateContent(Analysis $row): string
        {
            throw new ObsoleteAnalysisException('No PlannedSession for user 1 on 2026-08-31');
        }
    };
}

function fakeBoomRowJob(int $id): AnalyzeRowJob
{
    return new class ($id) extends AnalyzeRowJob {
        protected function generateContent(Analysis $row): string
        {
            throw new RuntimeException('boom');
        }
    };
}

function fakeContentFilterRowJob(int $id): AnalyzeRowJob
{
    return new class ($id) extends AnalyzeRowJob {
        protected function generateContent(Analysis $row): string
        {
            throw new ContentFilterException('content filtered');
        }
    };
}

function fakeGatewayBudgetRowJob(int $id): AnalyzeRowJob
{
    return new class ($id) extends AnalyzeRowJob {
        protected function generateContent(Analysis $row): string
        {
            throw new GatewayBudgetExceededException('LLM call failed: Budget has been exceeded!');
        }
    };
}

/** @param  ArrayObject<int, int>  $afterDoneCalls */
function fakeSupersededRowJob(int $id, string $newToken, ArrayObject $afterDoneCalls, bool $contentFilter = false): AnalyzeRowJob
{
    $generationToken = Analysis::query()->findOrFail($id)->generation_token;

    return new class ($id, $generationToken, $newToken, $afterDoneCalls, $contentFilter) extends AnalyzeRowJob {
        /** @param ArrayObject<int, int> $afterDoneCalls */
        public function __construct(
            int $analysisId,
            ?string $generationToken,
            private readonly string $newToken,
            private readonly ArrayObject $afterDoneCalls,
            private readonly bool $contentFilter,
        ) {
            parent::__construct($analysisId, $generationToken);
        }

        protected function generateContent(Analysis $row): string
        {
            Analysis::query()->whereKey($row->id)->update([
                'status' => AnalysisStatus::Queued,
                'generation_token' => $this->newToken,
            ]);

            if ($this->contentFilter) {
                throw new ContentFilterException('content filtered');
            }

            return 'generated';
        }

        protected function afterDone(Analysis $row, AnalysisService $service): void
        {
            $this->afterDoneCalls->append($row->id);
        }
    };
}

function fakeTransientRowJob(int $id, ?int $retryAfter = null): AnalyzeRowJob
{
    return new class ($id, $retryAfter) extends AnalyzeRowJob {
        public function __construct(int $analysisId, private readonly ?int $retryAfter)
        {
            parent::__construct($analysisId);
        }

        protected function generateContent(Analysis $row): string
        {
            throw new TransientUpstreamException('rate limited', $this->retryAfter);
        }
    };
}

/**
 * Bind a fake queue Job so `attempts()` and `release()` resolve against it,
 * letting a directly-invoked job exercise the requeue branch and assert the
 * release delay. The returned ArrayObject collects each release delay.
 *
 * @return ArrayObject<int, int>
 */
function attachFakeJob(AnalyzeRowJob $job, int $attempts): ArrayObject
{
    $released = new ArrayObject();
    /** @var JobContract&MockInterface $fake */
    $fake = Mockery::mock(JobContract::class);
    $fake->shouldReceive('attempts')->andReturn($attempts);
    $fake->shouldReceive('release')->andReturnUsing(function (int $delay) use ($released): void {
        $released->append($delay);
    });
    $job->setJob($fake);

    return $released;
}

/**
 * A failing job that records one entry per *billed* run, so a test can assert
 * the total number of real LLM calls a block cost end to end.
 *
 * @param  ArrayObject<int, int>  $calls
 */
function countingRowJob(int $id, ArrayObject $calls, Closure $fail): AnalyzeRowJob
{
    return new class ($id, $calls, $fail) extends AnalyzeRowJob {
        /** @param ArrayObject<int, int> $calls */
        public function __construct(int $analysisId, private readonly ArrayObject $calls, private readonly Closure $fail)
        {
            parent::__construct($analysisId);
        }

        protected function generateContent(Analysis $row): string
        {
            $this->calls->append($row->attempts);

            throw ($this->fail)();
        }
    };
}

function makeRowForRowJobTest(string $discriminator = '2026-05-18'): Analysis
{
    return Analysis::factory()->queued()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => 1,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => $discriminator,
    ]);
}

it('marks row Done with content on successful generation, and re-arms its retry budget', function (): void {
    $row = makeRowForRowJobTest();

    fakeSuccessRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Done)
        ->and($fresh->content)->toBe('generated')
        ->and($fresh->attempts)->toBe(0);
});

it('does not reclaim a Processing row on a duplicate delivery but permits a queue retry', function (): void {
    config([
        'llm.uri' => 'https://x.openai.azure.com',
        'llm.api_key' => 'fake',
    ]);
    $row = makeRowForRowJobTest();
    $row->update(['status' => AnalysisStatus::Processing, 'attempts' => Analysis::MAX_SELF_HEAL_ATTEMPTS]);

    $duplicate = fakeSuccessRowJob($row->id);
    attachFakeJob($duplicate, 1);
    $duplicate->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->status)->toBe(AnalysisStatus::Processing)
        ->and($row->refresh()->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and($row->refresh()->content)->toBeNull();

    $retryRow = makeRowForRowJobTest('2026-05-19');
    $retryRow->update([
        'status' => AnalysisStatus::Processing,
        'attempts' => 1,
    ]);
    $retry = fakeSuccessRowJob($retryRow->id);
    attachFakeJob($retry, 2);
    $retry->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($retryRow->refresh()->status)->toBe(AnalysisStatus::Done)
        ->and($retryRow->refresh()->attempts)->toBe(0)
        ->and($retryRow->refresh()->content)->toBe('generated');
});

it('does not run the completion hook after a newer generation takes ownership', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['generation_token' => 'older-generation']);
    $afterDoneCalls = new ArrayObject();

    fakeSupersededRowJob($row->id, 'newer-generation', $afterDoneCalls)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->status)->toBe(AnalysisStatus::Queued)
        ->and($row->refresh()->generation_token)->toBe('newer-generation')
        ->and($row->refresh()->content)->toBeNull()
        ->and($afterDoneCalls->count())->toBe(0);
});

it('does not record or advance a fallback after a newer generation takes ownership', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['generation_token' => 'older-generation']);
    $afterDoneCalls = new ArrayObject();
    $eventCount = ContentFilterEvent::query()->count();

    fakeSupersededRowJob($row->id, 'newer-generation', $afterDoneCalls, contentFilter: true)
        ->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->status)->toBe(AnalysisStatus::Queued)
        ->and($row->refresh()->generation_token)->toBe('newer-generation')
        ->and($row->refresh()->content)->toBeNull()
        ->and(ContentFilterEvent::query()->count())->toBe($eventCount)
        ->and($afterDoneCalls->count())->toBe(0);
});

it('reverts the row to Pending without billing when generation is paused', function (): void {
    // gateway unset -> generationPaused true. A job dispatched just before the
    // pause must not call the LLM; it reverts to Pending for ai:self-heal.
    config(['llm.uri' => '', 'llm.api_key' => '']);
    $row = makeRowForRowJobTest();

    fakeSuccessRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Pending)
        ->and($fresh->attempts)->toBe(0)  // never reached markProcessing
        ->and($fresh->content)->toBeNull();
});

/**
 * The gateway stays configured, so the budget is the only thing stopping this job.
 * Attributed to user 1, which is the owner {@see makeRowForRowJobTest()} implies:
 * a `*_user_*` subject type stores the athlete's id as its subject_id.
 */
function breachTheCeilingForRowJobTest(): void
{
    config(['llm.daily_cost_ceiling_per_user' => 1.0]);
    TokenUsage::query()->create([
        'user_id' => 1,
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => 2.50, 'model' => 'gpt-4o', 'created_at' => Carbon::now(),
    ]);
}

it('serves the row rule-based without billing when the spend ceiling tripped mid-flight', function (): void {
    breachTheCeilingForRowJobTest();
    $row = makeRowForRowJobTest();

    fakeSuccessRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Done)
        ->and($fresh->attempts)->toBe(0)
        ->and($fresh->content)->toBe(app(RuleBasedNarrationFiller::class)->fillFor($fresh))
        ->and($fresh->content)->not->toBe('generated');
});

it('leaves a Failed row Failed when the spend ceiling tripped mid-flight', function (): void {
    breachTheCeilingForRowJobTest();
    // Still under the retry budget, so the spent-budget halt above it cannot be
    // what settles this row: it reaches the pause guard as a genuine fault.
    $row = makeRowForRowJobTest();
    $row->update(['status' => AnalysisStatus::Failed, 'error' => 'narator meledak', 'attempts' => 1]);

    fakeSuccessRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Failed)
        ->and($fresh->error)->toBe('narator meledak')
        ->and($fresh->content)->toBeNull()
        ->and($fresh->attempts)->toBe(1);
});

it('marks row Failed without rethrowing for UnavailableException', function (): void {
    $row = makeRowForRowJobTest();

    fakeUnavailableRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Failed)
        ->and($fresh->error)->toBe('upstream down');
});

it('falls back to rule-based content (row Done) when generation content-filters', function (): void {
    $row = makeRowForRowJobTest();

    fakeContentFilterRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Done)
        ->and($fresh->content)->not->toBeEmpty()
        ->and($fresh->error)->toBeNull()
        ->and($fresh->served_by)->toBe(ServedBy::RuleBased)
        ->and($fresh->rule_based_reason)->toBe(AnalysisOrigin::ContentFilter);
});

it('serves the row rule-based, neither failed nor retried, when tokengate refuses the call for a spent key budget', function (): void {
    $row = makeRowForRowJobTest();
    $job = fakeGatewayBudgetRowJob($row->id);
    $released = attachFakeJob($job, 1);

    $job->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Done)
        ->and($fresh->error)->toBeNull()
        ->and($fresh->content)->toBe(app(RuleBasedNarrationFiller::class)->fillFor($fresh))
        ->and($fresh->served_by)->toBe(ServedBy::RuleBased)
        ->and($fresh->rule_based_reason)->toBe(AnalysisOrigin::Capped)
        ->and($released->getArrayCopy())->toBe([])
        ->and(app(CostCeilingLedger::class)->today()['degradedFills'])->toBe(1);
});

it('records a content-filter event on fallback so the rate is queryable', function (): void {
    $row = makeRowForRowJobTest();

    fakeContentFilterRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect(ContentFilterEvent::query()->where('kind', $row->analysis_type->value)->count())->toBe(1);
});

it('re-raises unexpected throwables so the queue can apply retry policy', function (): void {
    $row = makeRowForRowJobTest();

    expect(fn () => fakeBoomRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class)))
        ->toThrow(RuntimeException::class, 'boom');

    expect($row->refresh()->status)->toBe(AnalysisStatus::Failed);
});

it('no-ops when the row id no longer exists', function (): void {
    fakeSuccessRowJob(99999)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect(Analysis::query()->count())->toBe(0);
});

it('skips re-execution when status is already Done (idempotent)', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['status' => AnalysisStatus::Done, 'content' => 'previous']);

    fakeSuccessRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->content)->toBe('previous');
});

it('requeues (not fails) and releases on a transient error without Retry-After while tries remain', function (): void {
    $row = makeRowForRowJobTest();

    $job = fakeTransientRowJob($row->id);
    $released = attachFakeJob($job, attempts: 1);
    $job->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->status)->toBe(AnalysisStatus::Queued)
        ->and($released->getArrayCopy())->toBe([10]); // falls back to first backoff step
});

it('requeues and releases with the capped Retry-After when the upstream supplies one', function (): void {
    $row = makeRowForRowJobTest();

    $job = fakeTransientRowJob($row->id, retryAfter: 9999);
    $released = attachFakeJob($job, attempts: 1);
    $job->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->status)->toBe(AnalysisStatus::Queued)
        ->and($released->getArrayCopy())->toBe([600]); // capped at MAX_RETRY_AFTER_SECONDS
});

it('marks Failed and rethrows on a transient error once tries are exhausted', function (): void {
    $row = makeRowForRowJobTest();

    $job = fakeTransientRowJob($row->id);
    attachFakeJob($job, attempts: 3); // attempts() == tries, no slot left

    expect(fn () => $job->handle(app(AnalysisService::class), app(AnalysisRowState::class)))
        ->toThrow(TransientUpstreamException::class);

    expect($row->refresh()->status)->toBe(AnalysisStatus::Failed);
});

it('failed() marks a stranded Processing row Failed so it becomes re-dispatchable', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['status' => AnalysisStatus::Processing]);

    fakeSuccessRowJob($row->id)->failed(new RuntimeException('worker OOM'));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Failed)
        ->and($fresh->error)->toBe('worker OOM');
});

it('failed() does not clobber an already-Done row', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['status' => AnalysisStatus::Done, 'content' => 'kept']);

    fakeSuccessRowJob($row->id)->failed(new RuntimeException('worker OOM'));

    $fresh = $row->refresh();
    expect($fresh->status)->toBe(AnalysisStatus::Done)
        ->and($fresh->content)->toBe('kept');
});

it('gives each self-heal round its own queue tries, so a transient outage spends one attempt per round', function (): void {
    $row = makeRowForRowJobTest();
    $calls = new ArrayObject();
    $service = app(AnalysisService::class);
    $rowState = app(AnalysisRowState::class);

    foreach (range(1, Analysis::MAX_SELF_HEAL_ATTEMPTS) as $round) {
        if ($round > 1) {
            expect(Analysis::query()->stalled()->whereKey($row->id)->exists())->toBeTrue();
            $rowState->markQueued($row->refresh());
        }

        foreach ([1, 2] as $try) {
            $job = countingRowJob($row->id, $calls, fn (): Throwable => new TransientUpstreamException('upstream 500'));
            $released = attachFakeJob($job, attempts: $try);
            $job->handle($service, $rowState);

            expect($released->count())->toBe(1);
        }

        $job = countingRowJob($row->id, $calls, fn (): Throwable => new TransientUpstreamException('upstream 500'));
        attachFakeJob($job, attempts: 3);
        expect(fn () => $job->handle($service, $rowState))->toThrow(TransientUpstreamException::class);

        expect($row->refresh()->attempts)->toBe($round);
    }

    $fresh = $row->refresh();
    expect($calls->count())->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS * 3)
        ->and($fresh->status)->toBe(AnalysisStatus::Failed)
        ->and(Analysis::query()->stalled()->whereKey($row->id)->exists())->toBeFalse()
        ->and(Analysis::query()->deadLettered()->whereKey($row->id)->exists())->toBeTrue();
});

it('spends one attempt per try on a failure the queue retries by rethrowing, so it dead-letters within one round', function (): void {
    $row = makeRowForRowJobTest();
    $calls = new ArrayObject();
    $service = app(AnalysisService::class);
    $rowState = app(AnalysisRowState::class);

    foreach (range(1, Analysis::MAX_SELF_HEAL_ATTEMPTS) as $try) {
        $job = countingRowJob($row->id, $calls, fn (): Throwable => new RuntimeException('boom'));
        attachFakeJob($job, attempts: $try);
        expect(fn () => $job->handle($service, $rowState))->toThrow(RuntimeException::class);
    }

    $fresh = $row->refresh();
    expect($calls->count())->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and($fresh->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and(Analysis::query()->deadLettered()->whereKey($row->id)->exists())->toBeTrue();
});

it('spends one attempt per round on a failure the queue never retries', function (): void {
    $row = makeRowForRowJobTest();
    $calls = new ArrayObject();
    $service = app(AnalysisService::class);
    $rowState = app(AnalysisRowState::class);

    foreach (range(1, Analysis::MAX_SELF_HEAL_ATTEMPTS) as $round) {
        $rowState->markQueued($row->refresh());
        countingRowJob($row->id, $calls, fn (): Throwable => new UnavailableException('bad schema'))->handle($service, $rowState);
    }

    expect($calls->count())->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and($row->refresh()->attempts)->toBe(Analysis::MAX_SELF_HEAL_ATTEMPTS)
        ->and(Analysis::query()->deadLettered()->whereKey($row->id)->exists())->toBeTrue();
});

it('never spends the retry budget while generation is paused, so a pause cannot dead-letter a block', function (): void {
    config(['llm.uri' => '', 'llm.api_key' => '']);
    $row = makeRowForRowJobTest();
    $calls = new ArrayObject();
    $service = app(AnalysisService::class);
    $rowState = app(AnalysisRowState::class);

    // More paused runs than the whole budget: a cost ceiling that outlasts
    // several self-heal passes must still cost nothing and stay recoverable.
    foreach (range(1, Analysis::MAX_SELF_HEAL_ATTEMPTS + 2) as $ignored) {
        countingRowJob($row->id, $calls, fn (): Throwable => new RuntimeException('never reached'))->handle($service, $rowState);
    }

    $paused = $row->refresh();
    expect($calls->count())->toBe(0)
        ->and($paused->attempts)->toBe(0)
        ->and($paused->status)->toBe(AnalysisStatus::Pending)
        ->and(Analysis::query()->stalled()->whereKey($row->id)->exists())->toBeTrue();

    config(['llm.uri' => 'https://llm.test', 'llm.api_key' => 'key']);
    $rowState->markQueued($row->refresh());
    fakeSuccessRowJob($row->id)->handle($service, $rowState);

    $resumed = $row->refresh();
    expect($resumed->status)->toBe(AnalysisStatus::Done)
        ->and($resumed->attempts)->toBe(0);
});

it('still bills a manual re-trigger of a dead-lettered block, only refusing queue-driven re-entry', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['status' => AnalysisStatus::Failed, 'attempts' => Analysis::MAX_SELF_HEAL_ATTEMPTS]);
    $service = app(AnalysisService::class);
    $rowState = app(AnalysisRowState::class);

    $calls = new ArrayObject();
    countingRowJob($row->id, $calls, fn (): Throwable => new RuntimeException('never reached'))->handle($service, $rowState);

    expect($calls->count())->toBe(0);

    // Every dispatch path marks the row Queued first, which is what separates a
    // human "Try again" from the queue re-entering a row it already failed.
    $rowState->markQueued($row->refresh());
    fakeSuccessRowJob($row->id)->handle($service, $rowState);

    expect($row->refresh()->status)->toBe(AnalysisStatus::Done);
});

it('settles a budget-spent row stranded in Processing to Failed so it dead-letters', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['status' => AnalysisStatus::Processing, 'attempts' => Analysis::MAX_SELF_HEAL_ATTEMPTS]);

    $calls = new ArrayObject();
    $job = countingRowJob($row->id, $calls, fn (): Throwable => new RuntimeException('never reached'));
    attachFakeJob($job, 2);
    $job->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($calls->count())->toBe(0)
        ->and($row->refresh()->status)->toBe(AnalysisStatus::Failed)
        ->and(Analysis::query()->deadLettered()->whereKey($row->id)->exists())->toBeTrue();
});

/**
 * A row whose subject is gone for good must not sit Failed: /devtools/narration would
 * show it as "still auto-retrying" behind a Try again that cannot succeed, and
 * every hourly self-heal would burn an attempt proving it.
 */
it('deletes an obsolete row instead of failing it forever', function (): void {
    $row = makeRowForRowJobTest();

    fakeObsoleteRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->fresh())->toBeNull();
});

it('does not delete a newer generation when an obsolete job settles', function (): void {
    $row = makeRowForRowJobTest();
    $row->update(['generation_token' => 'older-generation']);

    $job = new class ($row->id, 'older-generation') extends AnalyzeRowJob {
        protected function generateContent(Analysis $row): string
        {
            Analysis::query()->whereKey($row->id)->update([
                'status' => AnalysisStatus::Queued,
                'generation_token' => 'newer-generation',
            ]);

            throw new ObsoleteAnalysisException('subject was replaced');
        }
    };

    $job->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->status)->toBe(AnalysisStatus::Queued)
        ->and($row->refresh()->generation_token)->toBe('newer-generation')
        ->and($row->refresh()->content)->toBeNull();
});

it('attributes the content-filter event to the athlete whose narration tripped it', function (): void {
    $row = makeRowForRowJobTest();

    fakeContentFilterRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect(ContentFilterEvent::query()->sole()->user_id)->toBe($row->subject_id);
});

it('marks a content-filter fallback as rule-based, so filler prose never reads as a narration', function (): void {
    $row = makeRowForRowJobTest();

    fakeContentFilterRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->served_by)->toBe(ServedBy::RuleBased);
});

it('marks a generated row as LLM-served', function (): void {
    $row = makeRowForRowJobTest();

    fakeSuccessRowJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($row->refresh()->served_by)->toBe(ServedBy::Llm);
});

it('stamps the row being narrated so its usage row can be joined back to it', function (): void {
    $row = makeRowForRowJobTest();
    $seen = null;

    new class ($row->id, $seen) extends AnalyzeRowJob {
        public function __construct(int $id, public mixed &$seen)
        {
            parent::__construct($id);
        }

        protected function generateContent(Analysis $analysisRow): string
        {
            $this->seen = app(NarratedAnalysis::class)->current();

            return 'generated';
        }
    }->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    expect($seen)->toBe($row->id)
        ->and(app(NarratedAnalysis::class)->current())->toBeNull();
});

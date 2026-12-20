<?php

declare(strict_types=1);

namespace App\Jobs\AI;

use App\Exceptions\AI\TransientUpstreamException;
use App\Exceptions\AI\UnavailableException;
use App\Models\AI\Analysis;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisSubjectMap;
use App\Services\AI\NarrationOrigin;
use App\Services\AI\AnalysisStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

#[Backoff(self::BACKOFF_SECONDS)]
#[Queue(self::QUEUE)]
#[Tries(self::TRIES)]
#[Timeout(360)]
abstract class AnalyzeBaseJob implements ShouldQueue
{
    use Queueable;

    /**
     * Narration runs on its own queue under its own Horizon supervisor: a
     * tool-calling agent takes several LLM round trips, which does not fit
     * the timeout the rest of the queue lives by, and holding a shared worker
     * that long would stall Strava ingest behind it.
     */
    public const string QUEUE = 'ai';

    private const int TRIES = 3;

    /** @var array<int, int> */
    private const array BACKOFF_SECONDS = [10, 60];

    /**
     * What started this job, stamped by {@see \App\Services\AI\AnalysisDispatcher}
     * at dispatch and restored into {@see NarrationOrigin} before generating, so
     * the metering row can attribute the call to its trigger rather than only to
     * the narrator that answered it. Serialized with the job, so it survives the
     * queue and a retry.
     */
    public AnalysisOrigin $origin = AnalysisOrigin::Unknown;

    final public ?string $generationToken = null;

    public function __construct(?string $generationToken = null)
    {
        if ($generationToken !== null) {
            $this->generationToken = $generationToken;
        }
    }

    /**
     * Put this job's origin in effect for the rest of its run. Called at the top
     * of every concrete handle(), so a long-lived worker never inherits the
     * previous job's attribution.
     */
    final protected function applyOrigin(): void
    {
        app(NarrationOrigin::class)->set($this->origin);
    }

    /**
     * Upper bound on a `Retry-After` release delay (seconds), so an oversized
     * upstream value cannot park a row for hours.
     */
    private const int MAX_RETRY_AFTER_SECONDS = 600;

    /** Recorded on a row halted by {@see self::haltForSpentRetryBudget()}. */
    private const string SPENT_BUDGET_ERROR = 'Retry budget exhausted before this attempt could run.';

    /**
     * Settle a generation failure, given callbacks that mark the affected
     * row(s) failed or re-queued.
     *
     * Any `TransientUpstreamException` is retryable while a `TRIES` slot remains:
     * re-queue the row(s) and release the job after the upstream `Retry-After`
     * when present, otherwise the configured backoff, capped at
     * {@see self::MAX_RETRY_AFTER_SECONDS}. The retry spends no row attempt
     * ({@see self::countsAttempt()}). A re-queued row is neither re-dispatchable
     * nor shown as "Try again", so a manual retry cannot race a second LLM call.
     *
     * Every other outcome ends this attempt failed: `UnavailableException` is
     * terminal and swallowed so the worker does not retry; anything else is
     * rethrown so the queue records it in `failed_jobs`.
     *
     * @param  iterable<Analysis>  $rows
     */
    protected function settleFailure(Throwable $e, iterable $rows, callable $markFailed, callable $markRequeued): void
    {
        if ($e instanceof TransientUpstreamException
            && $this->attempts() < self::TRIES) {
            $markRequeued();
            $this->release(min($e->retryAfterSeconds ?? $this->defaultBackoffSeconds(), self::MAX_RETRY_AFTER_SECONDS));

            return;
        }

        $markFailed();

        if (! $e instanceof UnavailableException) {
            throw $e;
        }
    }

    /**
     * First `BACKOFF_SECONDS` step, used as the release delay when a
     * transient failure carries no `Retry-After` hint.
     */
    private function defaultBackoffSeconds(): int
    {
        return self::BACKOFF_SECONDS[0];
    }

    /**
     * Refuse to bill a run the row's retry budget can no longer pay for, and
     * settle it so it dead-letters. Returns true to tell handle() to stop.
     *
     * `attempts` counts ai:self-heal rounds plus any rethrow or dead-worker
     * re-entry ({@see self::countsAttempt()}), bounded by
     * {@see Analysis::MAX_SELF_HEAL_ATTEMPTS}. Every dispatch leaves its row
     * Queued, so a row arriving Failed or Processing is a queue-driven re-entry;
     * a manual re-trigger still gets its run. A halted row that is not already
     * Failed is marked so.
     *
     * @param  iterable<Analysis>  $rows
     */
    protected function haltForSpentRetryBudget(AnalysisRowState $rowState, iterable $rows): bool
    {
        $spent = [];

        foreach ($rows as $row) {
            if (! self::retryBudgetSpent($row)) {
                return false;
            }

            $spent[] = $row;
        }

        if ($spent === []) {
            return false;
        }

        foreach ($spent as $row) {
            if ($row->status !== AnalysisStatus::Failed) {
                $rowState->markFailed($row, self::SPENT_BUDGET_ERROR, $this->generationToken);
            }
        }

        return true;
    }

    private static function retryBudgetSpent(Analysis $row): bool
    {
        return $row->status !== AnalysisStatus::Queued
            && $row->attempts >= Analysis::MAX_SELF_HEAL_ATTEMPTS;
    }

    /**
     * Whether this run spends a row attempt. A dispatch's first try does, and so
     * does a re-entry that finds a row not Queued (a rethrow retried, or a worker
     * that died mid-run); only a transient release re-queues its rows, so its
     * retry is free and each ai:self-heal round gets a full set of `TRIES`.
     *
     * @param  iterable<Analysis>  $rows
     */
    protected function countsAttempt(iterable $rows): bool
    {
        if ($this->attempts() <= 1) {
            return true;
        }

        foreach ($rows as $row) {
            if ($row->status !== AnalysisStatus::Queued) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse to bill while generation is paused (cost ceiling / AI off / gateway
     * unset). Returns true to tell handle() to stop.
     *
     * The ceiling is asked about the athlete these rows belong to (a group's rows
     * share one subject). Under the spend ceiling the rows are served from the
     * deterministic filler, except a row that arrived Failed, which keeps its
     * fault and dead-letter visibility. Every other pause reverts them to Pending
     * (before markProcessing, so no `attempts` burn) for ai:self-heal to
     * re-dispatch once generation resumes.
     *
     * @param  iterable<array-key, Analysis>  $rows
     */
    protected function haltForPausedGeneration(AnalysisService $service, AnalysisRowState $rowState, iterable $rows): bool
    {
        $rows = collect($rows);
        $first = $rows->first();
        $ownerId = $first instanceof Analysis
            ? AnalysisSubjectMap::ownerId($first->subject_type, $first->subject_id)
            : null;

        if ($service->costCeilingDegraded($ownerId)) {
            $this->degradeToRuleBased($rowState, $rows);

            return true;
        }

        if (! $service->generationPaused($ownerId)) {
            return false;
        }

        foreach ($rows as $row) {
            if ($row->status !== AnalysisStatus::Pending) {
                $rowState->revertToPending($row, $this->generationToken);
            }
        }

        return true;
    }

    /**
     * Serve these rows from the deterministic filler, as under the spend ceiling: at job start,
     * and when tokengate refuses the call mid-run because its key budget is spent.
     *
     * @param  iterable<array-key, Analysis>  $rows
     */
    protected function degradeToRuleBased(AnalysisRowState $rowState, iterable $rows): void
    {
        foreach ($rows as $row) {
            $rowState->degradeToRuleBased($row, $this->generationToken);
        }
    }
}

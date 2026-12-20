<?php

declare(strict_types=1);

namespace App\Jobs\AI;

use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\GatewayBudgetExceededException;
use App\Exceptions\AI\RejectedOutputException;
use App\Exceptions\AI\UnavailableException;
use App\Models\AI\Analysis;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\AI\NarratedAnalysis;
use App\Services\AI\RuleBased\RuleBasedNarrationFiller;
use App\Services\AI\ServedBy;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class AnalyzeGroupJob extends AnalyzeBaseJob
{
    /**
     * Row id per AnalysisType value for the rows this run is narrating, so
     * {@see self::narrating()} can attribute each narrator call's metering to
     * the block it paid for.
     *
     * @var array<string, int>
     */
    private array $pendingRowIds = [];

    /**
     * Whether each pending row (by AnalysisType value) was an early-pass row
     * at the moment generation started, captured before markProcessing so a
     * row that straddles the drain finishing mid-generation is still caught
     * by {@see AnalysisRowState::markDone()}'s `$startedEarly`.
     *
     * @var array<string, bool>
     */
    private array $startedEarlyByType = [];

    /**
     * Whether this run's claim spent a row attempt ({@see AnalyzeBaseJob::countsAttempt()}),
     * so a run that hands its rows back before narrating refunds only an attempt it took.
     */
    protected bool $attemptCounted = true;

    public function __construct(
        public readonly int $subjectId,
        public readonly ?string $discriminator = null,
        ?string $generationToken = null,
    ) {
        parent::__construct($generationToken);
    }

    final public function handle(AnalysisService $service, AnalysisRowState $rowState): void
    {
        $this->onGroupHandleStarted();
        $this->applyOrigin();

        $rows = $rowState->upsertGroupRows(
            static::subjectType(),
            $this->subjectId,
            $this->discriminator,
            static::groupedTypes(),
        );

        $ownedRows = $rows->filter(fn (Analysis $row): bool => $row->generation_token === $this->generationToken);
        if ($ownedRows->count() !== count(static::groupedTypes())) {
            return;
        }

        $pending = $ownedRows->filter(fn (Analysis $row): bool => $row->status !== AnalysisStatus::Done);
        if ($pending->isEmpty()) {
            return;
        }

        if ($this->attempts() <= 1 && $pending->contains(fn (Analysis $row): bool => $row->status === AnalysisStatus::Processing)) {
            return;
        }

        if ($this->haltForSpentRetryBudget($rowState, $pending)) {
            return;
        }

        if ($this->haltForPausedGeneration($service, $rowState, $pending)) {
            return;
        }

        $this->startedEarlyByType = $pending->mapWithKeys(
            fn (Analysis $row): array => [$row->analysis_type->value => $rowState->isEarlyPassRow($row)],
        )->all();

        $this->attemptCounted = $this->countsAttempt($pending);
        if (! $rowState->markGroupProcessing(
            $pending,
            $this->generationToken,
            allowProcessing: $this->attempts() > 1,
            countsAttempt: $this->attemptCounted,
        )) {
            return;
        }

        $this->pendingRowIds = $pending->mapWithKeys(
            fn (Analysis $row): array => [$row->analysis_type->value => $row->id],
        )->all();

        try {
            $subject = $this->resolveSubject($this->subjectId);
        } catch (UnavailableException $e) {
            // The atomic claim already charged these rows, so a missing subject
            // still consumes its bounded self-heal retry budget.
            $this->failPending($pending, $rowState, $e->getMessage());

            return;
        }

        // Computed inside the try so a failure here (DB blip, a future bug in a
        // fingerprintFor() override) goes through the same settleFailure()
        // handling as a generation failure, instead of throwing uncaught and
        // leaving pending rows stuck Processing until the raw queue retry gives up.
        $fingerprint = null;

        try {
            $fingerprint = $this->fingerprintFor($subject);
            $persistGenerated = function (AnalysisType $type, string $content) use ($pending, $rowState, $fingerprint): void {
                $key = $type->value;
                $row = $pending->get($key);

                if (! $row instanceof Analysis || ! $rowState->markDone(
                    $row,
                    $content,
                    ServedBy::Llm,
                    fingerprint: $fingerprint,
                    startedEarly: $this->startedEarlyByType[$key] ?? false,
                    generationToken: $this->generationToken,
                )) {
                    throw new UnavailableException('Narration group no longer owns this row');
                }
            };

            if ($this->finalizePending(
                $pending,
                $rowState,
                $this->generateAll($subject, $persistGenerated),
                ServedBy::Llm,
                $fingerprint,
            )) {
                $this->afterGroupDone($service);
            }
        } catch (ContentFilterException|RejectedOutputException $e) {
            // Even the continuity-stripped retry content-filtered, or the
            // validator rejected the rewrite too. Fill every pending row from the
            // rule-based narrator so the group settles Done with benign content
            // instead of dead-lettering or re-billing the whole group.
            $reason = $e instanceof ContentFilterException ? AnalysisOrigin::ContentFilter : AnalysisOrigin::RejectedOutput;
            if ($this->finalizePending(
                $pending,
                $rowState,
                $this->ruleBasedPayload($pending),
                ServedBy::RuleBased,
                $fingerprint,
                $reason,
            )) {
                Log::info('narrator.ai.'.$reason->value.'_fallback', [
                    'kind' => static::subjectType(),
                    'subject' => $this->subjectId,
                ]);
                $this->afterGroupDone($service);
            }
        } catch (GatewayBudgetExceededException) {
            $this->degradeToRuleBased($rowState, $pending);
        } catch (Throwable $e) {
            $this->settleFailure(
                $e,
                $pending,
                markFailed: fn () => $this->failPending($pending, $rowState, $e->getMessage()),
                markRequeued: fn () => $pending->each(function (Analysis $row) use ($rowState): void {
                    if ($row->status !== AnalysisStatus::Done) {
                        $rowState->markQueued($row, $this->generationToken);
                    }
                }),
            );
        }
    }

    /**
     * Last-resort hook when the worker dies (timeout / OOM / uncaught exit)
     * before `handle()` can settle the group, so rows stuck in `Processing`
     * are marked `Failed` and become re-dispatchable instead of spinning.
     */
    public function failed(Throwable $e): void
    {
        $rowState = app(AnalysisRowState::class);

        $pending = $rowState->upsertGroupRows(
            static::subjectType(),
            $this->subjectId,
            $this->discriminator,
            static::groupedTypes(),
        )->filter(fn (Analysis $row): bool => $row->generation_token === $this->generationToken
            && $row->status !== AnalysisStatus::Done
            && $row->status !== AnalysisStatus::Failed);

        $this->failPending($pending, $rowState, $e->getMessage());
    }

    /** @param Collection<string, Analysis> $pending */
    private function failPending(Collection $pending, AnalysisRowState $rowState, string $reason): void
    {
        foreach ($pending as $row) {
            if ($row->status !== AnalysisStatus::Done) {
                $rowState->markFailed($row, $reason, $this->generationToken);
            }
        }
    }

    /**
     * Run one of the group's narrator calls attributed to the row it produces,
     * so the usage it meters carries that row's id.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $generate
     * @return TReturn
     */
    protected function narrating(AnalysisType $type, Closure $generate): mixed
    {
        return app(NarratedAnalysis::class)->during($this->pendingRowIds[$type->value] ?? null, $generate);
    }

    /**
     * Rule-based content for each pending row, keyed the same way $pending is
     * (by AnalysisType value) so it drops straight into {@see finalizePending}.
     *
     * @param  Collection<string, Analysis>  $pending
     * @return array<string, string>
     */
    private function ruleBasedPayload(Collection $pending): array
    {
        $filler = app(RuleBasedNarrationFiller::class);

        return $pending->map(fn (Analysis $row): string => $filler->fillFor($row))->all();
    }

    /**
     * @param Collection<string, Analysis> $pending
     * @param array<string, string> $payload
     */
    private function finalizePending(
        Collection $pending,
        AnalysisRowState $rowState,
        array $payload,
        ServedBy $servedBy,
        ?string $fingerprint = null,
        ?AnalysisOrigin $ruleBasedReason = null,
    ): bool {
        try {
            return DB::transaction(function () use ($pending, $payload, $rowState, $fingerprint, $servedBy, $ruleBasedReason): bool {
                foreach ($payload as $key => $content) {
                    $row = $pending->get($key);
                    if (! $row instanceof Analysis || $row->status === AnalysisStatus::Done) {
                        continue;
                    }

                    if (! $rowState->markDone(
                        $row,
                        $content,
                        $servedBy,
                        fingerprint: $fingerprint,
                        ruleBasedReason: $ruleBasedReason,
                        startedEarly: $this->startedEarlyByType[$key] ?? false,
                        generationToken: $this->generationToken,
                    )) {
                        throw new UnavailableException('Narration group no longer owns this row');
                    }
                }

                return $pending->every(fn (Analysis $row): bool => $row->status === AnalysisStatus::Done);
            });
        } catch (Throwable $e) {
            foreach ($pending as $row) {
                $row->refresh();
            }

            if ($e instanceof UnavailableException) {
                return false;
            }

            throw $e;
        }
    }

    protected function onGroupHandleStarted(): void
    {
    }

    /**
     * A digest of the subject data that materially drives this group's narration,
     * stamped on each row at generation so a later re-sync can tell a real change
     * from noise. Null by default (most groups don't drive a resync refresh);
     * per-run groups override to fingerprint their activity.
     */
    protected function fingerprintFor(mixed $subject): ?string
    {
        return null;
    }

    /**
     * Hook fired once the whole group's rows are marked Done; chained group
     * narrators override it to dispatch the next chronological group. The
     * group-level analogue of {@see AnalyzeRowJob::afterDone}. No-op by default.
     * Overrides must be best-effort (swallow their own errors) so a chain-advance
     * failure never flips the already-Done, already-billed group back to Failed.
     */
    protected function afterGroupDone(AnalysisService $service): void
    {
        //
    }

    /**
     * @return array<int, AnalysisType>
     */
    abstract public static function groupedTypes(): array;

    abstract public static function subjectType(): string;

    abstract protected function resolveSubject(int $id): mixed;

    /**
     * @param  Closure(AnalysisType, string): void  $persistGenerated
     * @return array<string, string> keyed by AnalysisType value
     */
    abstract protected function generateAll(mixed $subject, Closure $persistGenerated): array;
}

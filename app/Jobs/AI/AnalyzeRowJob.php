<?php

declare(strict_types=1);

namespace App\Jobs\AI;

use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\GatewayBudgetExceededException;
use App\Exceptions\AI\ObsoleteAnalysisException;
use App\Models\AI\Analysis;
use App\Models\AI\ContentFilterEvent;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisSubjectMap;
use App\Services\AI\NarratedAnalysis;
use App\Services\AI\RuleBased\RuleBasedNarrationFiller;
use App\Services\AI\ServedBy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Pulse\Facades\Pulse;
use Throwable;

abstract class AnalyzeRowJob extends AnalyzeBaseJob
{
    public function __construct(public readonly int $analysisId, ?string $generationToken = null)
    {
        parent::__construct($generationToken);
    }

    final public function handle(AnalysisService $service, AnalysisRowState $rowState): void
    {
        $this->applyOrigin();

        $row = Analysis::query()->find($this->analysisId);
        if ($row === null || $row->status === AnalysisStatus::Done || $row->generation_token !== $this->generationToken) {
            return;
        }

        if ($this->attempts() <= 1 && $row->status === AnalysisStatus::Processing) {
            return;
        }

        if ($this->haltForSpentRetryBudget($rowState, [$row])) {
            return;
        }

        if ($this->haltForPausedGeneration($service, $rowState, [$row])) {
            return;
        }

        $startedEarly = $rowState->isEarlyPassRow($row);
        if (! $rowState->markProcessing(
            $row,
            $this->generationToken,
            allowProcessing: $this->attempts() > 1,
            countsAttempt: $this->countsAttempt([$row]),
        )) {
            return;
        }

        try {
            $content = app(NarratedAnalysis::class)->during(
                $row->id,
                fn (): string => $this->generateContent($row),
            );
            if ($rowState->markDone(
                $row,
                $content,
                ServedBy::Llm,
                fingerprint: $this->fingerprintFor($row),
                startedEarly: $startedEarly,
                generationToken: $this->generationToken,
            )) {
                $this->afterDone($row, $service);
            }
        } catch (ObsoleteAnalysisException $e) {
            // The subject is gone for good, so the row describes nothing. Left
            // Failed it would sit in /devtools/narration as "still auto-retrying" behind a
            // Try again that can never succeed, and burn a self-heal attempt
            // every hour proving it.
            if ($rowState->deleteObsoleteRow($row, $this->generationToken)) {
                Log::info('narrator.row.obsolete_deleted', [
                    'kind' => $row->analysis_type->value,
                    'subject' => $row->subject_id,
                    'discriminator' => $row->discriminator,
                    'reason' => $e->getMessage(),
                ]);
            }
        } catch (ContentFilterException) {
            // The continuity-stripped retry still content-filtered. Degrade to
            // rule-based content instead of dead-lettering: the user gets a
            // benign line, and (for chained narrators) that benign line becomes
            // the next prev_narrative, breaking the poison loop at its source.
            if ($rowState->markDone(
                $row,
                app(RuleBasedNarrationFiller::class)->fillFor($row),
                ServedBy::RuleBased,
                ruleBasedReason: AnalysisOrigin::ContentFilter,
                generationToken: $this->generationToken,
            )) {
                Log::info('narrator.ai.content_filter_fallback', [
                    'kind' => $row->analysis_type->value,
                    'subject' => $row->subject_id,
                ]);
                $this->recordContentFilterFallback($row);
                $this->afterDone($row, $service);
            }
        } catch (GatewayBudgetExceededException) {
            $this->degradeToRuleBased($rowState, [$row]);
        } catch (Throwable $e) {
            $this->settleFailure(
                $e,
                [$row],
                markFailed: fn () => $rowState->markFailed($row, $e->getMessage(), $this->generationToken),
                markRequeued: fn () => $rowState->markQueued($row, $this->generationToken),
            );
        }
    }

    /**
     * Last-resort hook when the worker dies (timeout / OOM / uncaught exit)
     * before `handle()` can settle the row, so a row stuck in `Processing` is
     * marked `Failed` and becomes re-dispatchable instead of spinning forever.
     */
    public function failed(Throwable $e): void
    {
        $row = Analysis::query()->find($this->analysisId);
        if ($row === null
            || $row->generation_token !== $this->generationToken
            || $row->status === AnalysisStatus::Done
            || $row->status === AnalysisStatus::Failed) {
            return;
        }

        app(AnalysisRowState::class)->markFailed($row, $e->getMessage(), $this->generationToken);
    }

    abstract protected function generateContent(Analysis $row): string;

    /**
     * A digest of the material this narration describes, stamped on the row so a
     * scheduled re-narration can skip the bill for an unchanged subject. Null
     * (the default) means the type does not track changes and its caller decides
     * when to re-narrate. Not written on the rule-based paths: a filler line is
     * not a narration of the material.
     */
    protected function fingerprintFor(Analysis $row): ?string
    {
        return null;
    }

    /**
     * Hook fired after a row is marked Done. Connected + chained narrators
     * override this to dispatch the next chronological link in their chain
     * (predecessor-Done-before-successor). No-op by default, so standalone
     * narrators keep their independent per-row behavior.
     */
    protected function afterDone(Analysis $row, AnalysisService $service): void
    {
        //
    }

    protected function discriminatorDate(Analysis $row): Carbon
    {
        return $row->discriminator !== null
            ? Carbon::parse($row->discriminator)
            : Carbon::today();
    }

    /**
     * Records the fallback so its rate is visible on /devtools/narration
     * (durable, analytics-schema) and on the /pulse AI pipeline card (7-day
     * trend, same mechanism as the `ai_failure` trend). Never throws: a
     * metering failure must not turn a successfully-degraded row Failed.
     */
    private function recordContentFilterFallback(Analysis $row): void
    {
        try {
            ContentFilterEvent::query()->create([
                'user_id' => AnalysisSubjectMap::ownerId($row->subject_type, $row->subject_id),
                'kind' => $row->analysis_type->value,
                'created_at' => Carbon::now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('content_filter_event.record_failed', [
                'kind' => $row->analysis_type->value,
                'error' => $e->getMessage(),
            ]);
        }

        Pulse::record('ai_content_filter_fallback', $row->analysis_type->value)->count();
    }
}

import type { ReactNode } from 'react';

import type { AnalysisPayload } from '@/types/inertia';

import AnalysisStatus from '@/components/temari/AnalysisStatus';
import { cn } from '@/lib/cn';
import { renderBold } from '@/lib/richText';

interface RecapCardProps {
    analysis: AnalysisPayload;
    /**
     * Rule-based prose shown while the LLM narration hasn't filled the block.
     * Omit for a kind with no rule-based fallback (monthly has none) — the
     * block then shows only AnalysisStatus's own pending/failed state.
     */
    fallback?: string;
    /** The in-progress period: suppress the manual trigger until it closes. */
    awaitingSchedule?: boolean;
    /** Empty-state copy shown when awaitingSchedule. Defaults to AnalysisStatus's own weekly wording. */
    awaitingScheduleLabel?: string;
    /** Chained kind: retry resumes the chain, regenerate is head-only. */
    isChainHead?: boolean;
    inertiaReloadProps?: string[];
    /** Metric chips: one wrapping row above the narration. */
    chips?: ReactNode;
    size?: 'week' | 'month';
    className?: string;
}

const DEFAULT_RELOAD_PROPS = ['weeklySnapshots', 'historicalSnapshots'];

/**
 * Temari's narrative recap for a week or a month: the period's chips, then the
 * narration. Shared shape for the Feed's weekly recap and the Calendar's monthly
 * recap so both read as the same feature at two grains.
 */
export default function RecapCard({
    analysis,
    fallback,
    awaitingSchedule = false,
    awaitingScheduleLabel,
    isChainHead = false,
    inertiaReloadProps = DEFAULT_RELOAD_PROPS,
    chips,
    size = 'week',
    className,
}: Readonly<RecapCardProps>) {
    return (
        <div
            className={cn(
                'rounded-md border border-border-strong bg-card shadow-e1',
                size === 'week' ? 'p-3' : 'p-3.5',
                className,
            )}
        >
            <div className="min-w-0 [&_p]:max-w-prose">
                {chips && (
                    <div
                        data-testid="recap-secondary"
                        className="mb-1.5 flex flex-wrap items-center gap-1.5"
                    >
                        {chips}
                    </div>
                )}
                <AnalysisStatus
                    analysis={analysis}
                    inertiaReloadProps={inertiaReloadProps}
                    awaitingSchedule={awaitingSchedule}
                    awaitingScheduleLabel={awaitingScheduleLabel}
                    chained
                    isChainHead={isChainHead}
                    size="sm"
                    collapsible
                    renderContent={(content) => (
                        <p className="narration m-0">{renderBold(content)}</p>
                    )}
                />
                {fallback && analysis.status !== 'done' && (
                    <p className="narration-dense m-0">
                        {awaitingSchedule && (
                            <span className="font-semibold text-text-3">
                                for now:{' '}
                            </span>
                        )}
                        {fallback}
                    </p>
                )}
            </div>
        </div>
    );
}

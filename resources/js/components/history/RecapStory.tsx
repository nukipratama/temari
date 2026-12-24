import type { ReactNode } from 'react';

import type { AnalysisPayload } from '@/types/inertia';

import AnalysisStatus from '@/components/temari/AnalysisStatus';
import { renderBold } from '@/lib/richText';

export interface RecapStoryProps {
    analysis: AnalysisPayload;
    /** Rule-based prose shown until the narration is written. A month has none. */
    fallback?: string;
    /** The period is still running, so its recap waits and cannot be asked for. */
    awaitingSchedule?: boolean;
    awaitingScheduleLabel?: string;
    /** Only the latest closed period may be reread. */
    isChainHead?: boolean;
    inertiaReloadProps: string[];
    /** The period's numbers, above the story. */
    stats?: ReactNode;
}

/** Temari's recap of a week or a month: the period's numbers, then her story. */
export default function RecapStory({
    analysis,
    fallback,
    awaitingSchedule = false,
    awaitingScheduleLabel,
    isChainHead = false,
    inertiaReloadProps,
    stats,
}: Readonly<RecapStoryProps>) {
    return (
        <div className="flex flex-col gap-2 [&_p]:max-w-prose">
            {stats}
            <AnalysisStatus
                analysis={analysis}
                inertiaReloadProps={inertiaReloadProps}
                awaitingSchedule={awaitingSchedule}
                awaitingScheduleLabel={awaitingScheduleLabel}
                chained
                isChainHead={isChainHead}
                size="sm"
                renderContent={(content) => (
                    <p className="type-body">{renderBold(content)}</p>
                )}
            />
            {fallback && analysis.status !== 'done' && (
                <p className="type-body">{fallback}</p>
            )}
        </div>
    );
}

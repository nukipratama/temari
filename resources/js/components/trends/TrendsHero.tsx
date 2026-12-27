import { useId, useState } from 'react';

import type { AnalysisPayload } from '@/types/inertia';

import AiOutageBanner from '@/components/AiOutageBanner';
import AnalysisStatus from '@/components/temari/AnalysisStatus';
import FoldToggle from '@/components/temari/FoldToggle';
import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import { useAnalysisTrigger } from '@/hooks/useAnalysisTrigger';
import { useCooldownCountdown } from '@/hooks/useCooldownCountdown';
import { formatDurationHMS } from '@/lib/pace';
import { renderBold } from '@/lib/richText';

import FitnessPanel, {
    type FitnessChartAnnotations,
    type FitnessTrendPoint,
} from './panels/FitnessPanel';
import SupportedPanel, { type SupportedHistory } from './panels/SupportedPanel';

const RELOAD_PROPS = ['narration'];

interface Read {
    /** The one line the hero speaks. */
    line: string;
    /** The rest of the read, for the opened view. */
    story: string;
}

/** A titled read speaks its title; the rule-based one its opening paragraph. */
function splitRead(analysis: AnalysisPayload): Read {
    const content = (analysis.content ?? '').trim();
    if (analysis.title) {
        return { line: analysis.title, story: content };
    }
    const [line = '', ...rest] = content.split('\n\n');

    return { line: line.trim(), story: rest.join('\n\n').trim() };
}

/**
 * Trends' opening: the supported time over the race's season, or long-term load
 * without one, with Temari's line on it and the full read behind `read more`.
 */
export default function TrendsHero({
    trend,
    annotations,
    season = null,
    analysis,
}: Readonly<{
    trend: ReadonlyArray<FitnessTrendPoint>;
    annotations?: FitnessChartAnnotations;
    /** The active race's season, when there is enough of it to lead with. */
    season?: { history: SupportedHistory; distanceM: number } | null;
    analysis: AnalysisPayload;
}>) {
    const {
        status,
        pending,
        pollingRetired,
        paused,
        retryAfterSeconds,
        trigger,
    } = useAnalysisTrigger(analysis, RELOAD_PROPS);
    const cooldown = useCooldownCountdown(retryAfterSeconds);
    const [open, setOpen] = useState(false);
    const storyId = useId();

    const read =
        !pending && status === 'done' && analysis.content !== null
            ? splitRead(analysis)
            : null;
    const writing =
        !paused && (pending || status === 'queued' || status === 'processing');
    const waitingLine =
        pollingRetired && !pending
            ? 'still processing, check back in a bit.'
            : "temari's thinking it over…";
    const hasStory = read !== null && read.story !== '';

    const voice = read && renderBold(read.line);
    const action =
        read === null ? (
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="type-body min-w-0 flex-1 basis-40">
                    {writing
                        ? waitingLine
                        : "temari's read is not written yet."}
                </p>
                {!writing && !paused && (
                    <button
                        type="button"
                        onClick={() => void trigger()}
                        disabled={cooldown > 0}
                        className="type-label pressable focus-ring-on-sky hit-area inline-flex min-h-9 items-center rounded-full border-[1.5px] border-current px-3.5 disabled:pointer-events-none disabled:opacity-60"
                    >
                        {cooldown > 0
                            ? `next in ${formatDurationHMS(cooldown)}`
                            : 'try again'}
                    </button>
                )}
            </div>
        ) : (
            hasStory && (
                <FoldToggle
                    expanded={open}
                    onClick={() => setOpen((was) => !was)}
                    controls={storyId}
                    className="hit-area focus-ring-on-sky text-current"
                />
            )
        );

    return (
        <>
            <div className="page-hero">
                {season === null ? (
                    <FitnessPanel
                        trend={trend}
                        annotations={annotations}
                        voice={voice}
                        action={action}
                    />
                ) : (
                    <SupportedPanel {...season} voice={voice} action={action} />
                )}
            </div>
            <AiOutageBanner />
            {hasStory && open && (
                <PageContainer className="pb-0">
                    <Card id={storyId}>
                        <AnalysisStatus
                            analysis={{
                                ...analysis,
                                title: null,
                                content: read.story,
                            }}
                            inertiaReloadProps={RELOAD_PROPS}
                            renderContent={(story) => (
                                <p className="narration max-w-prose">
                                    {renderBold(story)}
                                </p>
                            )}
                        />
                    </Card>
                </PageContainer>
            )}
        </>
    );
}

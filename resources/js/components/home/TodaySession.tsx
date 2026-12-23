import { Link, router } from '@inertiajs/react';
import { useId, useRef, useState } from 'react';

import type {
    AnalysisPayload,
    BriefingResult,
    RestDayEasePace,
    WeatherLine,
    WeekPlan,
    WeekPlanDay,
    WeeklySnapshot,
} from '@/types/inertia';

import AiOutageBanner from '@/components/AiOutageBanner';
import TodayNotes from '@/components/home/TodayNotes';
import AnalysisStatus from '@/components/temari/AnalysisStatus';
import { renderNarration } from '@/components/temari/Citation';
import EffortHero from '@/components/temari/EffortHero';
import FoldToggle from '@/components/temari/FoldToggle';
import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import PillButton from '@/components/ui/PillButton';
import { useAnalysisTrigger } from '@/hooks/useAnalysisTrigger';
import { useRecommendationView } from '@/hooks/useRecommendationView';
import { useSharedProps } from '@/hooks/useSharedProps';
import { showToast } from '@/hooks/useToast';
import { drawnHomeAnchors } from '@/lib/anchors';
import { type TodayIntervalsIcu } from '@/lib/intervalsIcu';
import { useTodayIso } from '@/lib/pace';
import { hardBudgetNote, planEditLanded } from '@/lib/plan';
import { leadingSentences, stripEdgeQuotes } from '@/lib/richText';
import { missedRow, sessionDetails, todayHero } from '@/lib/todayHero';
import { pillButtonVariants } from '@/lib/variants';

const RELOAD_PROPS = ['briefing'];
const NO_ANCHORS: ReadonlySet<string> = new Set();

interface BriefingLine {
    /** The one line the hero speaks; null while Temari has nothing to say. */
    line: string | null;
    /** The rest of a finished read, for the opened view. */
    rest: string;
}

/** A headlined briefing speaks its title; an older plain one its opening sentence. */
function splitBriefing(voice: AnalysisPayload): BriefingLine {
    const text = (voice.content ?? '').trim();
    if (voice.title) {
        return { line: voice.title, rest: text };
    }
    const lead = leadingSentences(text, 1);

    return {
        line: stripEdgeQuotes(lead) || null,
        rest: text.slice(lead.length).trim(),
    };
}

function useBriefingLine({ mascotVoice, firstRead }: BriefingResult) {
    const { status, pollingRetired, paused } = useAnalysisTrigger(
        mascotVoice,
        RELOAD_PROPS,
    );
    const { aiPauseRetriesFailed = false } = useSharedProps();
    const waiting = (line: string | null): BriefingLine => ({ line, rest: '' });

    if (status === 'done') {
        return splitBriefing(mascotVoice);
    }
    if (status === 'failed') {
        return waiting(
            paused && aiPauseRetriesFailed
                ? 'this will be written once temari is back.'
                : 'temari is taking a moment. try again shortly.',
        );
    }
    if (firstRead) {
        return waiting('temari is reading your first week…');
    }
    if (status === 'queued' || status === 'processing') {
        return waiting(
            pollingRetired
                ? 'still processing, check back in a bit.'
                : "temari's thinking it over…",
        );
    }

    return waiting(null);
}

function RestoreButton({ day }: Readonly<{ day: WeekPlanDay }>) {
    const [processing, setProcessing] = useState(false);

    const restore = () => {
        router.patch(
            `/plan/sessions/${day.id}`,
            { skipped: false, pinned: false },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: (page) => {
                    if (planEditLanded(page)) {
                        showToast('restored');
                    }
                },
            },
        );
    };

    return (
        <PillButton tone="horizon" disabled={processing} onClick={restore}>
            restore
        </PillButton>
    );
}

/**
 * The whole of today: the hero with the session and Temari's line, what the
 * day changes in the open beneath it, and her full read with the session's
 * detail behind `read more`.
 */
export default function TodaySession({
    briefing,
    weekPlan = null,
    snapshot = null,
    restDayEasePace = null,
    intervalsIcu = null,
    weatherLine = null,
}: Readonly<{
    briefing: BriefingResult;
    weekPlan?: WeekPlan | null;
    snapshot?: WeeklySnapshot | null;
    /** Deferred; only ever set on a planned rest day. */
    restDayEasePace?: RestDayEasePace | null;
    /** Null when intervals.icu is not connected or has not seen today yet. */
    intervalsIcu?: TodayIntervalsIcu | null;
    /** Today's rain or heat, only when it should change the run. */
    weatherLine?: WeatherLine | null;
}>) {
    const todayIso = useTodayIso();
    const today = weekPlan?.days.find((day) => day.date === todayIso) ?? null;
    const skipped = today?.skipped === true;
    const read = useBriefingLine(briefing);
    const [open, setOpen] = useState(false);
    const detailsId = useId();
    const recommendationRef = useRef<HTMLElement>(null);
    useRecommendationView(recommendationRef, today?.recommendation_token);

    let voice = read.line && renderNarration(read.line, NO_ANCHORS);
    let fullRead: AnalysisPayload = {
        ...briefing.mascotVoice,
        title: null,
        content: read.rest,
    };
    if (skipped) {
        voice = "skipped today. it won't be scored or count against your week.";
        fullRead = { ...fullRead, content: '' };
    } else if (weekPlan === null) {
        voice = "set one up and i'll lay out the weeks ahead.";
        fullRead = briefing.mascotVoice;
    }

    const session =
        today === null || skipped ? [] : sessionDetails(today, restDayEasePace);
    if (intervalsIcu === 'sent' && today !== null && !skipped) {
        session.push('sent to intervals.icu.');
    }
    const hasRead = fullRead.status === 'done' && Boolean(fullRead.content);
    const hasDetails = hasRead || session.length > 0;
    const hasAction = weekPlan === null || skipped || hasDetails;

    return (
        <section ref={recommendationRef}>
            <div id="anchor-session-today" className="page-hero">
                <EffortHero
                    {...todayHero(weekPlan, today, snapshot)}
                    voice={voice}
                    row={missedRow(weekPlan)}
                    action={
                        hasAction && (
                            <div className="flex flex-wrap items-center gap-x-5 gap-y-3">
                                {weekPlan === null && (
                                    <Link
                                        href="/plan"
                                        className={pillButtonVariants({
                                            tone: 'horizon',
                                        })}
                                    >
                                        set up a plan
                                    </Link>
                                )}
                                {skipped && <RestoreButton day={today} />}
                                {hasDetails && (
                                    <FoldToggle
                                        expanded={open}
                                        onClick={() => setOpen((was) => !was)}
                                        controls={detailsId}
                                        className="hit-area focus-ring-on-sky text-current"
                                    />
                                )}
                            </div>
                        )
                    }
                />
            </div>
            <AiOutageBanner />
            <PageContainer className="flex flex-col gap-4 pb-0 empty:hidden">
                {hasDetails && open && (
                    <Card id={detailsId} className="flex flex-col gap-4">
                        {session.length > 0 && (
                            <ul className="type-body flex flex-col gap-1">
                                {session.map((line) => (
                                    <li key={line}>{line}</li>
                                ))}
                            </ul>
                        )}
                        {hasRead && (
                            <AnalysisStatus
                                analysis={fullRead}
                                allowReanalyze={false}
                                renderContent={(text) => (
                                    <p className="narration max-w-prose">
                                        {renderNarration(
                                            text,
                                            drawnHomeAnchors(
                                                weekPlan,
                                                todayIso,
                                            ),
                                        )}
                                    </p>
                                )}
                            />
                        )}
                    </Card>
                )}
                {today !== null && !skipped && (
                    <TodayNotes
                        day={today}
                        weatherLine={weatherLine}
                        budgetNote={
                            weekPlan && hardBudgetNote(weekPlan, todayIso)
                        }
                        intervalsIcu={intervalsIcu}
                    />
                )}
            </PageContainer>
        </section>
    );
}

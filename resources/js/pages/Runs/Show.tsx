import { Head } from '@inertiajs/react';
import { useState } from 'react';

import type {
    Activity,
    ActivityDetail,
    AnalysisPayload,
    Mood,
    RunHardMinutes,
    RunPacingReview,
    SpeechAnalysisPayload,
    StoryLine,
} from '@/types/inertia';

import AiOutageBanner from '@/components/AiOutageBanner';
import TimeInZoneBar from '@/components/profile/TimeInZoneBar';
import AskAboutRun from '@/components/run/AskAboutRun';
import { EffortPicker, EffortSaved } from '@/components/run/EffortScore';
import LapsCarousel from '@/components/run/LapsCarousel';
import MapWeatherPanel from '@/components/run/MapWeatherPanel';
import PacingReview from '@/components/run/PacingReview';
import PastYouCard, { type PastYouMatch } from '@/components/run/PastYouCard';
import { type PrBib } from '@/components/run/PrBibStamp';
import RunHero from '@/components/run/RunHero';
import RunHydratingNotice from '@/components/run/RunHydratingNotice';
import RunLenses from '@/components/run/RunLenses';
import { type SameRoute } from '@/components/run/SameRouteLine';
import SplitsChart from '@/components/run/SplitsChart';
import VitalsCard from '@/components/run/VitalsCard';
import Eyebrow from '@/components/ui/Eyebrow';
import FoldCard from '@/components/ui/FoldCard';
import PageContainer from '@/components/ui/PageContainer';
import { appLayout } from '@/layouts/appLayout';
import { drawnRunAnchors } from '@/lib/anchors';
import { tapIsland } from '@/lib/lazyIsland';
import { formatAbsoluteId } from '@/lib/pace';
import { zonePctFromDetail } from '@/lib/runcard';
import { lapsMatchSplits } from '@/lib/splits';

import { useRunShow, type RunCardDetail } from './useRunShow';

const ShareCardModal = tapIsland(
    () => import('@/components/card/ShareCardModal'),
);

interface ShowProps {
    activity: Activity;
    detail: ActivityDetail;
    /** This view queued the run's detail + streams fetch; the page is still thin. */
    awaitingDetail?: boolean;
    card: RunCardDetail | null;
    storyLine: StoryLine | null;
    speechAnalysis: SpeechAnalysisPayload;
    runInsight: AnalysisPayload;
    /** Backend-computed mood used only until the post-run StoryLine is persisted. */
    moodFallback: Mood;
    /** This run is the head of the per-activity narration chain (latest run). */
    isChainHead: boolean;
    pastYou: PastYouMatch | null;
    sameRoute: SameRoute | null;
    prBib: PrBib | null;
    hardMinutes: RunHardMinutes | null;
    pacingReview: RunPacingReview | null;
}

function heartRateFact(avg: number, max: number | null | undefined): string {
    return max == null
        ? `average ${avg} bpm`
        : `average ${avg}, max ${max} bpm`;
}

export default function RunsShow({
    activity,
    detail,
    awaitingDetail = false,
    card,
    storyLine,
    speechAnalysis,
    runInsight,
    moodFallback,
    isChainHead,
    pastYou,
    sameRoute,
    prBib,
    hardMinutes,
    pacingReview,
}: Readonly<ShowProps>) {
    const [shareOpen, setShareOpen] = useState(false);
    const [editingEffort, setEditingEffort] = useState(false);
    const effortScore = detail.perceived_effort ?? null;
    const {
        summary,
        perKm,
        laps,
        partialSplit,
        mood,
        paceSec,
        hr,
        cardProps,
        shareData,
    } = useRunShow({ detail, card, storyLine, moodFallback });

    const zonePct = zonePctFromDetail(detail);
    const anchors = drawnRunAnchors(summary, perKm.length, zonePct);
    // The sync moment, not the run's own clock — analyzed_at is a true instant,
    // so it takes the absolute (date + local time) formatter.
    const syncedAt = formatAbsoluteId(activity.analyzed_at);

    return (
        <>
            <Head title={detail.name ?? 'Run'} />
            <div className="page-hero">
                <RunHero
                    detail={detail}
                    mood={mood}
                    duration={cardProps.duration}
                    paceSec={paceSec}
                    hr={hr}
                    awaitingDetail={awaitingDetail}
                    onShare={
                        shareData === null
                            ? undefined
                            : () => setShareOpen(true)
                    }
                    prBib={prBib}
                />
            </div>
            <AiOutageBanner />
            <PageContainer className="flex flex-col gap-4">
                <RunHydratingNotice hydrating={awaitingDetail} />

                {!awaitingDetail && <PastYouCard match={pastYou} />}

                {!awaitingDetail && (perKm.length > 0 || partialSplit) && (
                    <SplitsChart
                        rows={perKm}
                        partial={partialSplit}
                        hardMinutes={hardMinutes}
                        feelsLikeC={detail.weather_apparent_temp_c ?? null}
                        dewPointC={detail.weather_dew_point_c ?? null}
                    />
                )}

                {effortScore !== null && !editingEffort ? (
                    <EffortSaved
                        score={effortScore}
                        onChange={() => setEditingEffort(true)}
                    />
                ) : (
                    <EffortPicker
                        activityId={activity.id}
                        saved={effortScore}
                        onClose={() => setEditingEffort(false)}
                    />
                )}

                {!awaitingDetail && (
                    <>
                        {laps.length > 0 && !lapsMatchSplits(laps, perKm) && (
                            <LapsCarousel laps={laps} />
                        )}

                        {pacingReview && <PacingReview review={pacingReview} />}

                        <RunLenses
                            mood={mood}
                            story={speechAnalysis}
                            insight={runInsight}
                            isChainHead={isChainHead}
                            drawnAnchors={anchors}
                        />

                        <FoldCard
                            title={zonePct ? 'vitals and zones' : 'vitals'}
                            detail={
                                hr === null
                                    ? 'cadence, climb and load'
                                    : heartRateFact(hr, detail.max_heartrate)
                            }
                            findable
                        >
                            <div className="flex flex-col gap-5">
                                <VitalsCard detail={detail} summary={summary} />
                                {zonePct && (
                                    <TimeInZoneBar
                                        zones={zonePct}
                                        label="Time in zone · this run"
                                        anchored
                                    />
                                )}
                            </div>
                        </FoldCard>

                        <MapWeatherPanel
                            detail={detail}
                            sameRoute={sameRoute}
                        />

                        <FoldCard
                            title="ask about this run"
                            detail="temari answers from its numbers"
                        >
                            <AskAboutRun
                                activityId={activity.id}
                                summaryOnly={
                                    activity.ingest_state === 'summary'
                                }
                            />
                        </FoldCard>
                    </>
                )}

                <Eyebrow
                    kind="caption"
                    as="footer"
                    token="micro"
                    tone="ink-3"
                    className="mt-2 text-center"
                >
                    Synced from Strava · {syncedAt}
                    {activity.strava_external_id != null &&
                        ` · #${activity.strava_external_id}`}
                </Eyebrow>
            </PageContainer>
            {shareData !== null && (
                <ShareCardModal
                    asked={shareOpen}
                    onDownloadFailed={() => setShareOpen(false)}
                    open={shareOpen}
                    card={shareData}
                    onClose={() => setShareOpen(false)}
                />
            )}
        </>
    );
}

RunsShow.layout = appLayout;

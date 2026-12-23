import { Head } from '@inertiajs/react';

import type {
    BriefingResult,
    PastYouTrend,
    RestDayEasePace,
    WeatherLine,
    WeekPlan,
    WeeklySnapshot,
    WeekSize,
} from '@/types/inertia';

import AiOutageBanner from '@/components/AiOutageBanner';
import PastYouCard from '@/components/home/PastYouCard';
import RaceOutcomePrompt, {
    type PendingRaceOutcome,
} from '@/components/home/RaceOutcomePrompt';
import TimeTrialPrompt, {
    type PendingTimeTrial,
} from '@/components/home/TimeTrialPrompt';
import TodaySession from '@/components/home/TodaySession';
import WeekPlanWidget from '@/components/home/WeekPlanWidget';
import EmptyRunsState from '@/components/run/EmptyRunsState';
import PageContainer from '@/components/ui/PageContainer';
import { appLayout } from '@/layouts/appLayout';
import { type TodayIntervalsIcu } from '@/lib/intervalsIcu';

interface HomeProps {
    briefing: BriefingResult;
    snapshot: WeeklySnapshot | null;
    hasRuns: boolean;
    pastYouTrend?: PastYouTrend | null;
    weekPlan?: WeekPlan | null;
    weekSize?: WeekSize | null;
    /** Only shipped, deferred, on a planned rest day. */
    restDayEasePace?: RestDayEasePace | null;
    pendingRaceOutcome?: PendingRaceOutcome | null;
    pendingTimeTrial?: PendingTimeTrial | null;
    intervalsIcu?: TodayIntervalsIcu | null;
    weatherLine?: WeatherLine | null;
}

/**
 * Today: the colour hero with the session and Temari's line, anything waiting
 * on an answer, the week in bars, then you against past you. The deep stats
 * live on Trends.
 */
export default function Home({
    briefing,
    snapshot,
    hasRuns,
    pastYouTrend = null,
    weekPlan = null,
    weekSize = null,
    restDayEasePace = null,
    pendingRaceOutcome = null,
    pendingTimeTrial = null,
    intervalsIcu = null,
    weatherLine = null,
}: Readonly<HomeProps>) {
    return (
        <>
            <Head title="Home" />
            <h1 className="sr-only">today</h1>
            {!hasRuns ? (
                <>
                    <div className="page-hero">
                        <EmptyRunsState />
                    </div>
                    <AiOutageBanner />
                </>
            ) : (
                <>
                    <TodaySession
                        briefing={briefing}
                        weekPlan={weekPlan}
                        snapshot={snapshot}
                        restDayEasePace={restDayEasePace}
                        intervalsIcu={intervalsIcu}
                        weatherLine={weatherLine}
                    />
                    <PageContainer className="flex flex-col gap-6">
                        {pendingRaceOutcome !== null && (
                            <RaceOutcomePrompt race={pendingRaceOutcome} />
                        )}
                        {pendingTimeTrial !== null && (
                            <TimeTrialPrompt trial={pendingTimeTrial} />
                        )}
                        {weekPlan !== null && (
                            <WeekPlanWidget
                                weekPlan={weekPlan}
                                snapshot={snapshot}
                                weekSize={weekSize}
                            />
                        )}
                        {pastYouTrend !== null && (
                            <PastYouCard trend={pastYouTrend} />
                        )}
                    </PageContainer>
                </>
            )}
        </>
    );
}

Home.layout = appLayout;

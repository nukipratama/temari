import { Deferred, Head } from '@inertiajs/react';

import type {
    FitnessChartAnnotations,
    FitnessTrendPoint,
} from '@/components/trends/panels/FitnessPanel';
import type { SupportedHistory } from '@/components/trends/panels/SupportedPanel';
import type { RaceDistanceRecord } from '@/lib/records';
import type {
    AnalysisPayload,
    TrainingLoad,
    WeekComparison as WeekComparisonPayload,
} from '@/types/inertia';

import LoadBalanceCard from '@/components/trends/LoadBalanceCard';
import { hasSupportedSeason } from '@/components/trends/panels/SupportedPanel';
import RaceLine from '@/components/trends/RaceLine';
import RecordTiles from '@/components/trends/RecordTiles';
import TrendsHero from '@/components/trends/TrendsHero';
import {
    LoadBalanceSkeleton,
    RecordTilesSkeleton,
    TrendsHeroSkeleton,
    WeekSkeleton,
} from '@/components/trends/TrendsSkeleton';
import WeekComparison from '@/components/trends/WeekComparison';
import PageContainer from '@/components/ui/PageContainer';
import { useSharedProps } from '@/hooks/useSharedProps';
import { appLayout } from '@/layouts/appLayout';

interface TrendsProps {
    ctlTrend?: FitnessTrendPoint[];
    narration?: AnalysisPayload;
    weekComparison?: WeekComparisonPayload;
    load?: TrainingLoad | null;
    chartAnnotations?: FitnessChartAnnotations;
    records?: RaceDistanceRecord[];
    supportedHistory?: SupportedHistory | null;
}

/**
 * Trends: the time recent runs support over the race's season as the hero with
 * Temari's line, or long-term load without one, then this week, the load, the
 * records, and the race in one line. Each figure appears once.
 */
export default function Trends({
    ctlTrend,
    narration,
    weekComparison,
    load,
    chartAnnotations,
    records,
    supportedHistory,
}: Readonly<TrendsProps>) {
    const { activeRace } = useSharedProps();
    const season =
        activeRace && hasSupportedSeason(supportedHistory)
            ? { history: supportedHistory, distanceM: activeRace.distance_m }
            : null;

    return (
        <>
            <Head title="Trends" />
            <h1 className="sr-only">trends</h1>
            <Deferred
                data={[
                    'ctlTrend',
                    'chartAnnotations',
                    'narration',
                    'supportedHistory',
                ]}
                fallback={<TrendsHeroSkeleton />}
            >
                {() => (
                    <TrendsHero
                        trend={ctlTrend!}
                        annotations={chartAnnotations}
                        season={season}
                        analysis={narration!}
                    />
                )}
            </Deferred>
            <PageContainer className="flex flex-col gap-4">
                <Deferred data="weekComparison" fallback={<WeekSkeleton />}>
                    {() => <WeekComparison weekComparison={weekComparison!} />}
                </Deferred>
                <Deferred
                    data={[
                        'load',
                        'weekComparison',
                        'ctlTrend',
                        'chartAnnotations',
                        'supportedHistory',
                    ]}
                    fallback={<LoadBalanceSkeleton />}
                >
                    {() => (
                        <LoadBalanceCard
                            load={load ?? null}
                            window={weekComparison!.date_ranges.load}
                            trend={ctlTrend!}
                            annotations={chartAnnotations}
                            withLongTerm={season !== null}
                        />
                    )}
                </Deferred>
                <Deferred data="records" fallback={<RecordTilesSkeleton />}>
                    {() => <RecordTiles records={records!} />}
                </Deferred>
                <RaceLine race={activeRace ?? null} />
            </PageContainer>
        </>
    );
}

Trends.layout = appLayout;

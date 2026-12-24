import { Deferred, Head } from '@inertiajs/react';

import type {
    FitnessChartAnnotations,
    FitnessTrendPoint,
} from '@/components/trends/panels/FitnessPanel';
import type { RaceDistanceRecord } from '@/components/trends/RecordTiles';
import type { SupportedHistory } from '@/components/trends/SupportedOverTime';
import type {
    AnalysisPayload,
    TrainingLoad,
    WeekComparison as WeekComparisonPayload,
} from '@/types/inertia';

import LoadBalanceCard from '@/components/trends/LoadBalanceCard';
import RaceLine from '@/components/trends/RaceLine';
import RecordTiles from '@/components/trends/RecordTiles';
import SupportedOverTime from '@/components/trends/SupportedOverTime';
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
 * Trends: long-term load as the hero with Temari's line, then this week, what
 * the load is made of, the records, and the race in one line. Each figure
 * appears once.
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

    return (
        <>
            <Head title="Trends" />
            <h1 className="sr-only">trends</h1>
            <Deferred
                data={['ctlTrend', 'chartAnnotations', 'narration']}
                fallback={<TrendsHeroSkeleton />}
            >
                {() => (
                    <TrendsHero
                        trend={ctlTrend!}
                        annotations={chartAnnotations}
                        analysis={narration!}
                    />
                )}
            </Deferred>
            <PageContainer className="flex flex-col gap-4">
                <Deferred data="weekComparison" fallback={<WeekSkeleton />}>
                    {() => <WeekComparison weekComparison={weekComparison!} />}
                </Deferred>
                <Deferred
                    data={['load', 'weekComparison', 'ctlTrend']}
                    fallback={<LoadBalanceSkeleton />}
                >
                    {() => (
                        <LoadBalanceCard
                            load={load ?? null}
                            window={weekComparison!.date_ranges.load}
                            trend={ctlTrend!}
                        />
                    )}
                </Deferred>
                <Deferred data="records" fallback={<RecordTilesSkeleton />}>
                    {() => <RecordTiles records={records!} />}
                </Deferred>
                <RaceLine race={activeRace ?? null} />
                <Deferred data="supportedHistory" fallback={<></>}>
                    {() =>
                        activeRace && (
                            <SupportedOverTime
                                history={supportedHistory ?? null}
                                distanceM={activeRace.distance_m}
                            />
                        )
                    }
                </Deferred>
            </PageContainer>
        </>
    );
}

Trends.layout = appLayout;

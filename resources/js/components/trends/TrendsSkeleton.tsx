import AiOutageBanner from '@/components/AiOutageBanner';
import EffortHero from '@/components/temari/EffortHero';
import RaceLine from '@/components/trends/RaceLine';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton from '@/components/ui/Skeleton';
import { useSharedProps } from '@/hooks/useSharedProps';

export function TrendsHeroSkeleton() {
    return (
        <>
            <div className="page-hero">
                <EffortHero
                    tone="rest"
                    gauge={false}
                    action={
                        <div
                            role="status"
                            aria-label="Loading"
                            className="h-88"
                        />
                    }
                />
            </div>
            <AiOutageBanner />
        </>
    );
}

export function WeekSkeleton() {
    return <Skeleton className="h-28 w-full rounded-panel" />;
}

export function LoadBalanceSkeleton() {
    return <Skeleton className="h-21 w-full rounded-panel" />;
}

export function RecordTilesSkeleton() {
    return <Skeleton className="h-76 w-full rounded-panel" />;
}

export default function TrendsSkeleton() {
    const { activeRace } = useSharedProps();

    return (
        <>
            <h1 className="sr-only">trends</h1>
            <TrendsHeroSkeleton />
            <PageContainer reveal={false} className="flex flex-col gap-4">
                <WeekSkeleton />
                <LoadBalanceSkeleton />
                <RecordTilesSkeleton />
                <RaceLine race={activeRace ?? null} />
            </PageContainer>
        </>
    );
}

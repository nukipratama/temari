import AiOutageBanner from '@/components/AiOutageBanner';
import HistoryNav from '@/components/history/HistoryNav';
import EffortHero from '@/components/temari/EffortHero';
import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton, { SkeletonRows } from '@/components/ui/Skeleton';

/** The room a hero's big figure takes, held while the number is on its way. */
export function HeroFigureSkeleton() {
    return <div className="type-hero mt-1">&nbsp;</div>;
}

export function FeedHeroSkeleton() {
    return (
        <EffortHero
            tone="unknown"
            gauge={false}
            heading={<h1 className="type-body font-bold">history</h1>}
            action={<HeroFigureSkeleton />}
        />
    );
}

export function FeedRunsSkeleton() {
    return (
        <Card>
            <SkeletonRows count={4} />
        </Card>
    );
}

export function MonthRecapSkeleton() {
    return <Skeleton className="h-16 w-full rounded-panel" />;
}

export function CalendarGridSkeleton() {
    return <SkeletonRows count={6} />;
}

export default function HistorySkeleton({ href }: Readonly<{ href: string }>) {
    const query = href.split('?')[1] ?? '';
    const calendar = new URLSearchParams(query).get('view') === 'calendar';

    return (
        <>
            <div className="page-hero">
                <FeedHeroSkeleton />
            </div>
            <AiOutageBanner />
            <PageContainer reveal={false} className="flex flex-col gap-4">
                <HistoryNav active={calendar ? 'calendar' : 'feed'} />
                {calendar ? (
                    <>
                        <MonthRecapSkeleton />
                        <Card>
                            <CalendarGridSkeleton />
                        </Card>
                    </>
                ) : (
                    <FeedRunsSkeleton />
                )}
            </PageContainer>
        </>
    );
}

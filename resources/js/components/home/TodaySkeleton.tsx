import AiOutageBanner from '@/components/AiOutageBanner';
import EffortHero from '@/components/temari/EffortHero';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton, { SkeletonWeekBars } from '@/components/ui/Skeleton';

/** The day's color is not known yet, so the hero waits in the dark one, at its usual height. */
export default function TodaySkeleton() {
    return (
        <>
            <h1 className="sr-only">today</h1>
            <div className="page-hero">
                <EffortHero
                    tone="unknown"
                    day={null}
                    week={null}
                    action={<div className="h-42" />}
                />
            </div>
            <AiOutageBanner />
            <PageContainer reveal={false} className="flex flex-col gap-6">
                <SkeletonWeekBars />
                <Skeleton className="h-20 w-full rounded-panel" />
            </PageContainer>
        </>
    );
}

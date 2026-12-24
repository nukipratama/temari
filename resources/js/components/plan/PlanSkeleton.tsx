import EffortHero from '@/components/temari/EffortHero';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton, { SkeletonWeekBars } from '@/components/ui/Skeleton';

/** The day's color is not known yet, so the hero waits in the dark one, at its usual height. */
export default function PlanSkeleton() {
    return (
        <>
            <h1 className="sr-only">plan</h1>
            <div className="page-hero">
                <EffortHero
                    tone="unknown"
                    gauge={false}
                    action={<div className="h-48" />}
                />
            </div>
            <PageContainer reveal={false} className="flex flex-col gap-4">
                <SkeletonWeekBars />
                <Skeleton className="h-28 w-full rounded-panel" />
                <Skeleton className="h-19 w-full rounded-panel" />
            </PageContainer>
        </>
    );
}

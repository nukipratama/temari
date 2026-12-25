import AiOutageBanner from '@/components/AiOutageBanner';
import EffortHero from '@/components/temari/EffortHero';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton, { SkeletonChart } from '@/components/ui/Skeleton';

/**
 * The run's color is not known yet, so its hero waits in the dark one, at its
 * usual height. Draws the effort picker's block unless the run is known to have
 * a saved effort.
 */
export default function RunShowSkeleton({
    effortSaved = null,
}: Readonly<{ effortSaved?: boolean | null }>) {
    return (
        <>
            <div className="page-hero">
                <EffortHero
                    tone="unknown"
                    heading={<div className="hero-bar-row mb-3 h-11" />}
                    action={<div className="h-32" />}
                />
            </div>
            <AiOutageBanner />
            <PageContainer reveal={false} className="flex flex-col gap-4">
                <Skeleton className="h-20 rounded-panel" />
                <SkeletonChart />
                {effortSaved !== true && (
                    <section>
                        <Skeleton className="h-[196px] rounded-panel" />
                    </section>
                )}
                <Skeleton className="h-20 rounded-panel" />
            </PageContainer>
        </>
    );
}

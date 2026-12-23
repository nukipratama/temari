import AiOutageBanner from '@/components/AiOutageBanner';
import EffortHero from '@/components/temari/EffortHero';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton from '@/components/ui/Skeleton';
import { cn } from '@/lib/cn';

const WEEK_BARS = [
    ['mon', 'h-10'],
    ['tue', 'h-12'],
    ['wed', 'h-10'],
    ['thu', 'h-14'],
    ['fri', 'h-1'],
    ['sat', 'h-10'],
    ['sun', 'h-20'],
] as const;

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
                <div>
                    <Skeleton className="h-6 w-44" />
                    <div className="mt-3 grid h-32 grid-cols-7 items-end gap-1">
                        {WEEK_BARS.map(([day, height]) => (
                            <Skeleton
                                key={day}
                                className={cn('rounded-sm', height)}
                            />
                        ))}
                    </div>
                </div>
                <Skeleton className="h-20 w-full rounded-panel" />
            </PageContainer>
        </>
    );
}

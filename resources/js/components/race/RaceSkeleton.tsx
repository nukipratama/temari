import RaceHeading from '@/components/race/RaceHeading';
import EffortHero from '@/components/temari/EffortHero';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton from '@/components/ui/Skeleton';
import { useSharedProps } from '@/hooks/useSharedProps';
import { daysUntilId } from '@/lib/pace';
import { raceWhen } from '@/lib/raceGoal';

/** The race's name and day are already on every page, so only its times wait. */
export default function RaceSkeleton() {
    const { activeRace, today } = useSharedProps();
    const days = activeRace ? daysUntilId(activeRace.race_date, today) : null;

    return (
        <>
            <div className="page-hero">
                <EffortHero
                    tone={days === 0 ? 'race' : 'rest'}
                    heading={
                        <RaceHeading
                            name={
                                activeRace
                                    ? (activeRace.name ?? 'your race')
                                    : undefined
                            }
                            line={
                                activeRace && days !== null
                                    ? raceWhen(activeRace.race_date, days)
                                    : undefined
                            }
                        />
                    }
                    gauge={false}
                    action={
                        <div
                            role="status"
                            aria-label="Loading"
                            className="h-70"
                        />
                    }
                />
            </div>
            <PageContainer reveal={false} className="flex flex-col gap-4">
                <Skeleton className="h-19 w-full rounded-panel" />
                <Skeleton className="h-19 w-full rounded-panel" />
            </PageContainer>
        </>
    );
}

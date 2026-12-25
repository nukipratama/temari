import AiOutageBanner from '@/components/AiOutageBanner';
import { ProfileHeading } from '@/components/profile/ProfileHero';
import EffortHero from '@/components/temari/EffortHero';
import FaceRing from '@/components/temari/FaceRing';
import PageContainer from '@/components/ui/PageContainer';
import Skeleton from '@/components/ui/Skeleton';
import { useSharedProps } from '@/hooks/useSharedProps';

export function PacesSkeleton() {
    return <Skeleton className="h-74 w-full rounded-panel" />;
}

export function ZonesSkeleton() {
    return <Skeleton className="h-57 w-full rounded-panel" />;
}

export default function ProfileSkeleton() {
    const { auth } = useSharedProps();

    return (
        <>
            <div className="page-hero">
                <EffortHero
                    tone="rest"
                    heading={
                        <ProfileHeading
                            name={auth.user?.first_name || 'runner'}
                        />
                    }
                    gauge={
                        <FaceRing
                            tone="rest"
                            ring="dotted"
                            pose="easy"
                            className="mx-auto"
                        />
                    }
                    action={
                        <div
                            role="status"
                            aria-label="Loading"
                            className="h-22"
                        />
                    }
                />
            </div>
            <AiOutageBanner />
            <PageContainer reveal={false} className="flex flex-col gap-4">
                <Skeleton className="h-58 w-full rounded-panel" />
                <PacesSkeleton />
                <ZonesSkeleton />
            </PageContainer>
        </>
    );
}

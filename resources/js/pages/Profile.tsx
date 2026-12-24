import { Deferred, Head } from '@inertiajs/react';

import type { TimeInZone } from '@/components/profile/TimeInZoneBar';
import type { RaceDistanceRecord } from '@/lib/records';
import type { AnalysisPayload } from '@/types/inertia';

import AiOutageBanner from '@/components/AiOutageBanner';
import FitnessEstimateCard from '@/components/profile/FitnessEstimateCard';
import HeartRateZonesCard from '@/components/profile/HeartRateZonesCard';
import PaceTargetsCard, {
    type TrainingPaces,
    type VdotSource,
    type WeekSession,
} from '@/components/profile/PaceTargetsCard';
import ProfileHero, {
    type LifetimeStats,
} from '@/components/profile/ProfileHero';
import {
    PacesSkeleton,
    ZonesSkeleton,
} from '@/components/profile/ProfileSkeleton';
import ProfileVoiceCard from '@/components/profile/ProfileVoiceCard';
import RecordsRow from '@/components/profile/RecordsRow';
import { Icon, StravaIcon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import { useSharedProps } from '@/hooks/useSharedProps';
import { appLayout } from '@/layouts/appLayout';
import { pillButtonVariants } from '@/lib/variants';

interface IdentityPayload {
    name: string;
    first_run_at: string | null;
    member_since: string | null;
    strava_connected: boolean;
}

interface FitnessPayload {
    vdot: number | null;
    quality_vdot: number | null;
    vdot_source: VdotSource | null;
    threshold_pace_sec: number | null;
    threshold_confidence: string | null;
    training_paces: TrainingPaces | null;
    week_sessions: WeekSession[];
}

interface ProfileProps {
    identity: IdentityPayload;
    stats: LifetimeStats;
    profileVoice?: AnalysisPayload;
    records: RaceDistanceRecord[];
    fitness?: FitnessPayload | null;
    timeInZone?: TimeInZone | null;
}

export default function Profile({
    identity,
    stats,
    profileVoice,
    records,
    fitness,
    timeInZone,
}: Readonly<ProfileProps>) {
    const { auth, stravaSync } = useSharedProps();
    const firstName = auth.user?.first_name ?? identity.name.split(' ')[0];

    return (
        <>
            <Head title="Profile" />
            <ProfileHero
                name={firstName || 'runner'}
                firstRunAt={identity.first_run_at}
                stats={stats}
                timeInZone={timeInZone}
                action={
                    stravaSync?.state === 'revoked' ? (
                        <a
                            href="/auth/strava/redirect?from=/profile"
                            className={pillButtonVariants({ tone: 'horizon' })}
                        >
                            <Icon
                                icon={StravaIcon}
                                width={14}
                                height={14}
                                aria-hidden
                            />
                            reconnect Strava
                        </a>
                    ) : undefined
                }
            />
            <AiOutageBanner />
            <PageContainer className="flex flex-col gap-4">
                {profileVoice && <ProfileVoiceCard analysis={profileVoice} />}
                <Deferred data="fitness" fallback={<PacesSkeleton />}>
                    {() =>
                        fitness?.training_paces ? (
                            <PaceTargetsCard
                                paces={fitness.training_paces}
                                source={fitness.vdot_source}
                                weekSessions={fitness.week_sessions}
                            />
                        ) : null
                    }
                </Deferred>
                {stats.has_activity && (
                    <Deferred data="timeInZone" fallback={<ZonesSkeleton />}>
                        {() => (
                            <HeartRateZonesCard zones={timeInZone ?? null} />
                        )}
                    </Deferred>
                )}
                <Deferred data="fitness" fallback={<></>}>
                    {() => (
                        <FitnessEstimateCard
                            vdot={fitness?.vdot ?? null}
                            thresholdPaceSec={
                                fitness?.threshold_pace_sec ?? null
                            }
                        />
                    )}
                </Deferred>
                <RecordsRow records={records} />
            </PageContainer>
        </>
    );
}

Profile.layout = appLayout;

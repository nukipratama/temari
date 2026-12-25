import { Deferred, Head, router, usePoll } from '@inertiajs/react';
import { CalendarX, Pencil } from 'lucide-react';
import { useEffect, useState } from 'react';

import type { RacePrefill } from '@/components/race/RaceGoalForm';
import type {
    ClosedRace,
    LaterRace,
    LongestRunShortfall,
    PastRace,
    RaceDetails,
    RacePacing,
    RaceProjection,
} from '@/types/inertia';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import LongestRunCard from '@/components/race/LongestRunCard';
import RaceDuel from '@/components/race/RaceDuel';
import RaceHeading from '@/components/race/RaceHeading';
import RaceOutcomeCard from '@/components/race/RaceOutcomeCard';
import RacePacingCard from '@/components/race/RacePacingCard';
import RaceResultHero, {
    leadsWithResult,
} from '@/components/race/RaceResultHero';
import RaceSkeleton from '@/components/race/RaceSkeleton';
import SteppingStoneCard from '@/components/race/SteppingStoneCard';
import EffortHero from '@/components/temari/EffortHero';
import FaceRing from '@/components/temari/FaceRing';
import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import PillButton from '@/components/ui/PillButton';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import { appLayout } from '@/layouts/appLayout';
import { tapIsland } from '@/lib/lazyIsland';
import { daysUntilId, useTodayIso } from '@/lib/pace';
import { RACE_DEMO_BLOCKED } from '@/lib/raceGoal';

interface ProjectionPayload extends RaceProjection {
    /** Fitted Riegel exponent — carried by the payload, not drawn. */
    exponent: number;
}

interface RaceProps {
    has_race: boolean;
    race?: RaceDetails | null;
    projection?: ProjectionPayload | null;
    pacing?: RacePacing | null;
    /** Undefined until it loads; null when the longest run gets far enough. */
    longest_run?: LongestRunShortfall | null;
    /** Undefined until it loads, after the rest; 'pending' while it is worked out; null when there is none to offer. */
    later_race?: LaterRace | 'pending' | null;
    /** The race that just closed, while a new date still moves it. */
    closed_race?: ClosedRace | null;
    past_races?: PastRace[];
}

const RaceGoalForm = tapIsland(() => import('@/components/race/RaceGoalForm'));

const FORM_ID = 'race-goal-form';

const LATER_RACE_POLL_MS = 1000;

const LATER_RACE_WAIT_MS = 120_000;

/**
 * Race opens on the target against the time recent runs support, or, with no
 * race ahead, on the last result or the way to set one. The stepping stone,
 * the pacing and the goal form wait behind a tap, but race day opens the
 * pacing. The Riegel projection only backs the form's typed-goal warning.
 */
export default function Race({
    has_race: hasRace,
    race = null,
    projection = null,
    pacing = null,
    longest_run: longestRun = null,
    later_race: laterRace,
    closed_race: closedRace = null,
    past_races: pastRaces = [],
}: Readonly<RaceProps>) {
    const today = useTodayIso();
    const [editing, setEditing] = useState(false);
    const [offer, setOffer] = useState<{ id: number; prefill: RacePrefill }>();
    const [confirmingClear, setConfirmingClear] = useState(false);
    const {
        open: demoBlocked,
        setOpen: setDemoBlocked,
        guard,
    } = useDemoGuard();

    const findingLaterRace = laterRace === 'pending';
    const { start, stop } = usePoll(
        LATER_RACE_POLL_MS,
        { only: ['later_race'] },
        { autoStart: false, mode: 'rest' },
    );

    useEffect(() => {
        if (!findingLaterRace) {
            stop();

            return;
        }

        start();
        const giveUp = setTimeout(stop, LATER_RACE_WAIT_MS);

        return () => clearTimeout(giveUp);
    }, [findingLaterRace, start, stop]);

    const openWith = (prefill: RacePrefill) => {
        setOffer((last) => ({ id: (last?.id ?? 0) + 1, prefill }));
        setEditing(true);
    };
    const toggleForm = () => {
        setOffer(undefined);
        setEditing((open) => !open);
    };
    const keep = (kept: 'target' | 'date', only: string[]) =>
        guard(() =>
            router.post(
                `/race/${race?.id}/kept`,
                { kept },
                { preserveScroll: true, only },
            ),
        );
    const editable = closedRace ? { ...closedRace, race_date: '' } : race;
    const asksForLaterRace = laterRace === null && !race?.date_kept;

    const pastResult = hasRace ? undefined : pastRaces.find(leadsWithResult);
    const setRace = (label: string, tone: 'horizon' | 'muted' = 'horizon') => (
        <PillButton
            aria-expanded={editing}
            aria-controls={FORM_ID}
            onClick={toggleForm}
            tone={tone}
        >
            {label}
        </PillButton>
    );
    const form = (
        <div id={FORM_ID} className="empty:hidden">
            {editing && (
                <RaceGoalForm
                    key={offer?.id ?? (closedRace ? 'closed' : 'open')}
                    asked
                    onDownloadFailed={() => setEditing(false)}
                    prefill={offer?.prefill}
                    hasRace={hasRace || closedRace !== null}
                    race={editable}
                    projection={projection}
                    onSaved={() => setEditing(false)}
                />
            )}
        </div>
    );
    const earlierCards = pastRaces
        .filter((past) => past !== pastResult)
        .map((past) => <RaceOutcomeCard key={past.id} race={past} />);

    if (!hasRace) {
        return (
            <>
                <Head title="Race" />
                {pastResult ? (
                    <RaceResultHero
                        key={pastResult.id}
                        race={pastResult}
                        action={setRace('set your next race')}
                    />
                ) : (
                    <div className="page-hero">
                        <EffortHero
                            tone="rest"
                            heading={<RaceHeading />}
                            gauge={
                                <FaceRing
                                    tone="rest"
                                    ring="dotted"
                                    className="mx-auto"
                                />
                            }
                            voice="no race yet. pick one to train for."
                            action={setRace('set a race')}
                        />
                    </div>
                )}
                <PageContainer className="flex flex-col gap-4">
                    {pastResult?.outcome.state === 'pending' && (
                        <div>{setRace('set a race', 'muted')}</div>
                    )}
                    {form}
                    {pastResult?.outcome.state === 'confirmed' && (
                        <RaceOutcomeCard
                            key={pastResult.id}
                            race={pastResult}
                            correcting
                        />
                    )}
                    {earlierCards}
                </PageContainer>
            </>
        );
    }

    return (
        <>
            <Head title="Race" />
            <Deferred
                data={['race', 'projection', 'pacing', 'longest_run']}
                fallback={<RaceSkeleton />}
            >
                {() =>
                    race && (
                        <>
                            <div className="page-hero">
                                <RaceDuel
                                    race={race}
                                    ambition={race.ambition}
                                    support={race.support}
                                />
                            </div>
                            <PageContainer className="flex flex-col gap-4 pb-4">
                                <SteppingStoneCard
                                    ambition={race.ambition}
                                    settled={race.target_kept || race.race_week}
                                    onLaterRace={
                                        asksForLaterRace
                                            ? () => openWith({})
                                            : undefined
                                    }
                                    onAim={(goal_time_sec) =>
                                        openWith({ goal_time_sec })
                                    }
                                    onKeep={() => keep('target', ['race'])}
                                />
                                {longestRun && (
                                    <LongestRunCard
                                        longestRun={longestRun}
                                        laterRace={
                                            findingLaterRace
                                                ? undefined
                                                : laterRace
                                        }
                                        race={race}
                                        onLaterRace={(race_date) =>
                                            openWith({ race_date })
                                        }
                                        onKeep={() =>
                                            keep('date', ['race', 'later_race'])
                                        }
                                    />
                                )}
                                {pacing && (
                                    <RacePacingCard
                                        raceId={race.id}
                                        pacing={pacing}
                                        raceDay={
                                            daysUntilId(
                                                race.race_date,
                                                today,
                                            ) === 0
                                        }
                                    />
                                )}
                                <div className="flex items-center justify-between gap-3">
                                    <PillButton
                                        aria-expanded={editing}
                                        aria-controls={FORM_ID}
                                        onClick={toggleForm}
                                        tone="muted"
                                        size="xs"
                                    >
                                        <Icon
                                            icon={Pencil}
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                        edit race
                                    </PillButton>
                                    <button
                                        type="button"
                                        onClick={() => setConfirmingClear(true)}
                                        className="type-label pressable focus-ring hit-area rounded-xs p-1 text-ember-ink transition hover:opacity-80"
                                    >
                                        clear race
                                    </button>
                                </div>
                            </PageContainer>
                            <TemariNudgeModal
                                open={confirmingClear}
                                onClose={() => setConfirmingClear(false)}
                                pose="concerned"
                                title={`clear ${race.name ?? 'your race'}?`}
                                body="your plan goes back to a steady rhythm with regular deloads."
                                primaryLabel="clear race"
                                primaryIcon={CalendarX}
                                primaryTone="danger"
                                secondaryLabel="keep it"
                                onPrimary={() => {
                                    setConfirmingClear(false);
                                    guard(() => router.delete('/race'));
                                }}
                            />
                            <DemoBlockedModal
                                open={demoBlocked}
                                onClose={() => setDemoBlocked(false)}
                                {...RACE_DEMO_BLOCKED}
                            />
                        </>
                    )
                }
            </Deferred>
            {/* A save reloads the deferred race, so the form sits outside it to keep what was typed when one is rejected. */}
            {(race || editing) && (
                <PageContainer className="flex flex-col gap-4 pt-0">
                    {form}
                    <Deferred data="past_races" fallback={<></>}>
                        {() => <>{earlierCards}</>}
                    </Deferred>
                </PageContainer>
            )}
        </>
    );
}

Race.layout = appLayout;

import { Deferred, Head, router } from '@inertiajs/react';
import { CalendarX, Pencil } from 'lucide-react';
import { useState } from 'react';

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
import { RaceBodySkeleton } from '@/components/race/RaceSkeleton';
import SteppingStoneCard from '@/components/race/SteppingStoneCard';
import TemariNudgeModal from '@/components/temari/TemariNudgeModal';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import PillButton from '@/components/ui/PillButton';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import { appLayout } from '@/layouts/appLayout';
import { tapIsland } from '@/lib/lazyIsland';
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
    /** Undefined until it loads, after the rest; null when there is none to offer. */
    later_race?: LaterRace | null;
    /** The race that just closed, while a new date still moves it. */
    closed_race?: ClosedRace | null;
    past_races?: PastRace[];
}

const RaceGoalForm = tapIsland(() => import('@/components/race/RaceGoalForm'));

const FORM_ID = 'race-goal-form';

/**
 * Race leads with the target against the time recent runs support: one duel
 * card under a compact header, with the goal form folded behind "edit race".
 * The Riegel projection only backs the form's typed-goal warning.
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
    const [editing, setEditing] = useState(false);
    const [offer, setOffer] = useState<{ id: number; prefill: RacePrefill }>();
    const [confirmingClear, setConfirmingClear] = useState(false);
    const {
        open: demoBlocked,
        setOpen: setDemoBlocked,
        guard,
    } = useDemoGuard();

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

    return (
        <>
            <Head title="Race" />
            <PageContainer>
                <RaceHeading />

                {hasRace ? (
                    <Deferred
                        data={['race', 'projection', 'pacing', 'longest_run']}
                        fallback={<RaceBodySkeleton />}
                    >
                        {() =>
                            race && (
                                <>
                                    <RaceDuel
                                        race={race}
                                        ambition={race.ambition}
                                        support={race.support}
                                        className="mt-4"
                                    />
                                    <SteppingStoneCard
                                        ambition={race.ambition}
                                        settled={
                                            race.target_kept || race.race_week
                                        }
                                        onLaterRace={
                                            asksForLaterRace
                                                ? () => openWith({})
                                                : undefined
                                        }
                                        onAim={(goal_time_sec) =>
                                            openWith({ goal_time_sec })
                                        }
                                        onKeep={() => keep('target', ['race'])}
                                        className="mt-4"
                                    />
                                    {longestRun && (
                                        <LongestRunCard
                                            longestRun={longestRun}
                                            laterRace={laterRace}
                                            race={race}
                                            onLaterRace={(race_date) =>
                                                openWith({ race_date })
                                            }
                                            onKeep={() =>
                                                keep('date', [
                                                    'race',
                                                    'later_race',
                                                ])
                                            }
                                            className="mt-4"
                                        />
                                    )}
                                    {pacing && (
                                        <RacePacingCard
                                            raceId={race.id}
                                            pacing={pacing}
                                            className="mt-4"
                                        />
                                    )}
                                    <div className="mt-3 flex items-center justify-between gap-3 border-t border-dashed border-border pt-3">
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
                                            onClick={() =>
                                                setConfirmingClear(true)
                                            }
                                            className="pressable focus-ring hit-area rounded-xs p-1 text-xs font-bold text-ember-ink transition hover:opacity-80"
                                        >
                                            clear race
                                        </button>
                                    </div>
                                    <TemariNudgeModal
                                        open={confirmingClear}
                                        onClose={() =>
                                            setConfirmingClear(false)
                                        }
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
                ) : (
                    <div className="mt-4 flex flex-col items-start gap-3">
                        <p className="text-sm leading-relaxed text-text-2">
                            set a race and temari compares your target with what
                            your recent runs support.
                        </p>
                        <PillButton
                            aria-expanded={editing}
                            aria-controls={FORM_ID}
                            onClick={toggleForm}
                            tone="muted"
                            size="xs"
                        >
                            set a race
                        </PillButton>
                    </div>
                )}

                <Deferred data="past_races" fallback={<></>}>
                    {() =>
                        pastRaces.map((past) => (
                            <RaceOutcomeCard
                                key={past.id}
                                race={past}
                                className="mt-4"
                            />
                        ))
                    }
                </Deferred>

                <div id={FORM_ID}>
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
                            className="mt-3"
                        />
                    )}
                </div>
            </PageContainer>
        </>
    );
}

Race.layout = appLayout;

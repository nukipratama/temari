import { type ReactNode, useId, useState } from 'react';

import type { PastRace } from '@/types/inertia';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import FinishTimeForm from '@/components/race/FinishTimeForm';
import RaceHeading from '@/components/race/RaceHeading';
import EffortHero from '@/components/temari/EffortHero';
import FaceRing from '@/components/temari/FaceRing';
import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import PillButton from '@/components/ui/PillButton';
import { useRaceOutcome } from '@/hooks/useRaceOutcome';
import { formatDurationHMS, formatNaiveIdDate, formatPace } from '@/lib/pace';
import {
    RACE_DEMO_BLOCKED,
    raceKmLabel,
    resultAgainstGoal,
} from '@/lib/raceGoal';

const HERO_LINK =
    'type-label pressable focus-ring-on-sky hit-area rounded-xs disabled:pointer-events-none disabled:opacity-60';

/** Whether the race still has something for the page to open on: a result, or the question of one. */
export function leadsWithResult(race: PastRace | undefined): race is PastRace {
    return (
        race !== undefined &&
        (race.outcome.state === 'pending' ||
            (race.outcome.state === 'confirmed' &&
                race.outcome.finish_time_sec !== null))
    );
}

function headingOf(race: PastRace) {
    return (
        <RaceHeading
            name={race.name ?? 'your race'}
            line={formatNaiveIdDate(race.race_date)}
        />
    );
}

function resultVoice(goalSec: number, finishSec: number): string {
    const target = `target ${formatDurationHMS(goalSec)}`;
    if (finishSec === goalSec) {
        return `${target}, and you hit it.`;
    }

    return finishSec < goalSec
        ? `${target}, and you beat it.`
        : `${target}. not this time.`;
}

function Finished({
    race,
    finishSec,
    action,
}: Readonly<{ race: PastRace; finishSec: number; action: ReactNode }>) {
    const { met, label } = resultAgainstGoal(race.goal_time_sec, finishSec);

    return (
        <div className="page-hero">
            <EffortHero
                tone="rest"
                heading={headingOf(race)}
                gauge={
                    <FaceRing
                        tone="rest"
                        ring="whole"
                        pose={met ? 'blazing' : 'easy'}
                        className="mx-auto"
                    />
                }
                figure={formatDurationHMS(finishSec)}
                facts={[
                    label,
                    raceKmLabel(race.distance_m),
                    `${formatPace(finishSec / (race.distance_m / 1000))}/km`,
                ]}
                voice={resultVoice(race.goal_time_sec, finishSec)}
                action={action}
            />
        </div>
    );
}

function Asking({ race }: Readonly<{ race: PastRace }>) {
    const outcome = useRaceOutcome(race.id);
    const [typing, setTyping] = useState(false);
    const formId = useId();
    const { suggestion } = race.outcome;
    const target = `target ${formatDurationHMS(race.goal_time_sec)}`;

    return (
        <>
            <div className="page-hero">
                <EffortHero
                    tone="rest"
                    heading={headingOf(race)}
                    gauge={
                        <FaceRing
                            tone="rest"
                            ring={suggestion ? 'whole' : 'dotted'}
                            className="mx-auto"
                        />
                    }
                    figure={
                        suggestion
                            ? formatDurationHMS(suggestion.elapsed_time_sec)
                            : undefined
                    }
                    facts={
                        suggestion
                            ? [
                                  suggestion.name ?? 'run',
                                  raceKmLabel(suggestion.distance_m),
                                  target,
                              ]
                            : []
                    }
                    voice={suggestion ? 'is this your race?' : 'how did it go?'}
                    action={
                        <div className="flex flex-wrap items-center gap-x-5 gap-y-3">
                            {suggestion && (
                                <PillButton
                                    tone="horizon"
                                    disabled={outcome.processing}
                                    onClick={() =>
                                        outcome.confirmRun(
                                            suggestion.activity_id,
                                        )
                                    }
                                >
                                    yes, save it
                                </PillButton>
                            )}
                            <button
                                type="button"
                                aria-expanded={typing}
                                aria-controls={formId}
                                onClick={() => setTyping((was) => !was)}
                                className={HERO_LINK}
                            >
                                enter my time
                            </button>
                            <button
                                type="button"
                                disabled={outcome.processing}
                                onClick={outcome.didNotRun}
                                className={HERO_LINK}
                            >
                                didn&apos;t run
                            </button>
                        </div>
                    }
                />
            </div>
            <div id={formId}>
                {typing && (
                    <PageContainer className="pb-0">
                        <Card>
                            <FinishTimeForm
                                processing={outcome.processing}
                                onSave={outcome.saveTime}
                            />
                        </Card>
                    </PageContainer>
                )}
            </div>
            <DemoBlockedModal
                open={outcome.demoBlocked}
                onClose={outcome.closeDemoBlocked}
                {...RACE_DEMO_BLOCKED}
            />
        </>
    );
}

/** The race that just passed: the question of how it went, then its result against the target. */
export default function RaceResultHero({
    race,
    action,
}: Readonly<{
    race: PastRace;
    /** The way to the next race, once this one is answered. */
    action: ReactNode;
}>) {
    const { state, finish_time_sec: finishSec } = race.outcome;

    return state === 'confirmed' && finishSec !== null ? (
        <Finished race={race} finishSec={finishSec} action={action} />
    ) : (
        <Asking race={race} />
    );
}

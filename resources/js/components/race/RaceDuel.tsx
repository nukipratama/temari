import type { RaceAmbition, RaceSupport } from '@/types/inertia';

import RaceHeading from '@/components/race/RaceHeading';
import EffortHero from '@/components/temari/EffortHero';
import FaceRing from '@/components/temari/FaceRing';
import TemariMascot from '@/components/temari/TemariMascot';
import {
    daysUntilId,
    formatDurationHMS,
    formatPace,
    useTodayIso,
} from '@/lib/pace';
import {
    ambitionBand,
    ambitionNote,
    goalGap,
    raceKmLabel,
    raceWhen,
    supportedBasisLine,
    supportedEyebrow,
} from '@/lib/raceGoal';

interface RaceDuelProps {
    race: {
        name: string | null;
        race_date: string;
        distance_m: number;
        goal_time_sec: number;
    };
    ambition: RaceAmbition;
    support: RaceSupport;
}

/** The line runs a little past both times, so neither mark sits on its end. */
const LINE_MARGIN = 0.02;

function placeOnLine(timeSec: number, goalSec: number, supportedSec: number) {
    const slowest = Math.max(goalSec, supportedSec) * (1 + LINE_MARGIN);
    const fastest = Math.min(goalSec, supportedSec) * (1 - LINE_MARGIN);

    return ((slowest - timeSec) / (slowest - fastest)) * 100;
}

function TimeFigure({
    label,
    time,
    chars,
    className,
}: Readonly<{
    label: string;
    time: string;
    /** The longer of the two times, so both are set at one size. */
    chars: number;
    className?: string;
}>) {
    return (
        <div className={className}>
            <p className="type-label">{label}</p>
            <p
                className="type-figure mt-1 whitespace-nowrap"
                style={{ fontSize: `min(3.25rem, ${175 / chars}cqi)` }}
            >
                {time}
            </p>
        </div>
    );
}

/** From slower to faster: Temari where recent runs are, a mark at the target. */
function GapLine({
    goalSec,
    supportedSec,
    label,
}: Readonly<{ goalSec: number; supportedSec: number; label: string }>) {
    const supported = placeOnLine(supportedSec, goalSec, supportedSec);
    const goal = placeOnLine(goalSec, goalSec, supportedSec);

    return (
        <div className="mt-3">
            <div aria-hidden="true" className="relative pt-13">
                <div
                    className="absolute top-0 -translate-x-1/2"
                    style={{ left: `${supported}%` }}
                >
                    <TemariMascot
                        pose="easy"
                        size={52}
                        faceOnly
                        color="currentColor"
                    />
                </div>
                <div className="relative h-3 rounded-full bg-cream/17">
                    <div
                        data-supported
                        className="h-full rounded-full bg-horizon"
                        style={{ width: `${supported}%` }}
                    />
                    <div
                        data-target
                        className="absolute -inset-y-2 w-1 -translate-x-1/2 rounded-full bg-cream"
                        style={{ left: `${goal}%` }}
                    />
                </div>
            </div>
            <div className="type-label mt-3 grid grid-cols-[1fr_auto_1fr] gap-2">
                <span aria-hidden="true">slower</span>
                <span className="font-bold">{label}</span>
                <span aria-hidden="true" className="text-right">
                    faster
                </span>
            </div>
        </div>
    );
}

/**
 * The race still to run: its target facing the time recent runs support, with
 * the gap on a line between them. Race day shows the target alone, in lime.
 */
export default function RaceDuel({
    race,
    ambition,
    support,
}: Readonly<RaceDuelProps>) {
    const days = daysUntilId(race.race_date, useTodayIso());
    const goalSec = race.goal_time_sec;
    const goal = formatDurationHMS(goalSec);
    const supportedSec = ambition.supported_time_sec;
    const heading = (
        <RaceHeading
            name={race.name ?? 'your race'}
            line={raceWhen(race.race_date, days)}
        />
    );

    if (days === 0) {
        return (
            <EffortHero
                tone="race"
                heading={heading}
                gauge={
                    <FaceRing
                        tone="race"
                        ring="whole"
                        pose="blazing"
                        className="mx-auto"
                    />
                }
                figure={goal}
                facts={[
                    'your target',
                    raceKmLabel(race.distance_m),
                    `${formatPace(goalSec / (race.distance_m / 1000))}/km`,
                ]}
                voice="race day. start easy, finish strong."
            />
        );
    }

    if (supportedSec === null) {
        return (
            <EffortHero
                tone="rest"
                heading={heading}
                gauge={
                    <FaceRing tone="rest" ring="dotted" className="mx-auto" />
                }
                figure={goal}
                facts={['your target', raceKmLabel(race.distance_m)]}
                action={
                    <p className="type-body">
                        {ambitionNote(ambition, support)}
                    </p>
                }
            />
        );
    }

    const supported = formatDurationHMS(supportedSec);
    const chars = Math.max(goal.length, supported.length);
    const compared =
        ambition.state !== 'unknown' && ambition.state !== 'low_evidence';
    const ground = [ambitionBand(ambition), supportedBasisLine(ambition)]
        .filter((part) => part !== null)
        .join(' · ');

    return (
        <EffortHero
            tone="rest"
            heading={heading}
            gauge={
                <>
                    <div className="grid grid-cols-2 gap-3">
                        <TimeFigure
                            label="your target"
                            time={goal}
                            chars={chars}
                            className="@container"
                        />
                        <TimeFigure
                            label={supportedEyebrow(ambition)}
                            time={supported}
                            chars={chars}
                            className="@container text-right"
                        />
                    </div>
                    {compared && (
                        <GapLine
                            goalSec={goalSec}
                            supportedSec={supportedSec}
                            label={goalGap(goalSec, supportedSec).label}
                        />
                    )}
                </>
            }
            voice={ambitionNote(ambition, support)}
            action={ground && <p className="type-label">{ground}</p>}
        />
    );
}

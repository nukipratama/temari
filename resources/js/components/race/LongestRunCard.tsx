import type { LaterRace, LongestRunShortfall } from '@/types/inertia';

import { Card } from '@/components/ui/card';
import PillButton from '@/components/ui/PillButton';
import Skeleton from '@/components/ui/Skeleton';
import { formatNaiveMonthDayId } from '@/lib/pace';
import { raceKmLabel } from '@/lib/raceGoal';

interface LongestRunCardProps {
    longestRun: LongestRunShortfall;
    /** Undefined while it is looked for; null when there is none to offer. */
    laterRace: LaterRace | null | undefined;
    race: { race_date: string; distance_m: number };
    onLaterRace: (raceDate: string) => void;
    onKeep: () => void;
}

/** How far the longest run gets before race day when that is short of the race, and the race day that would let it get there. */
export default function LongestRunCard({
    longestRun,
    laterRace,
    race,
    onLaterRace,
    onKeep,
}: Readonly<LongestRunCardProps>) {
    const { km, tapering } = longestRun;
    const laterDay = laterRace && formatNaiveMonthDayId(laterRace.race_date);

    return (
        <Card render={<section aria-label="longest run before race day" />}>
            <h2 className="type-title">longest run before race day</h2>
            <p className="mt-2 flex flex-wrap items-baseline gap-x-2">
                <span className="type-figure whitespace-nowrap">
                    {km}
                    <span className="type-title ml-1"> km</span>
                </span>
                <span className="type-label text-text-2">
                    of {raceKmLabel(race.distance_m)}
                </span>
            </p>
            <p className="type-body mt-2 text-text-2">
                {tapering
                    ? `your longest run going in is ${km} km. it's too late to add more safely, so start easy.`
                    : `long runs grow at most 10% at a time, so yours gets to ${km} km before race day.`}
                {laterRace &&
                    ` a race on ${laterDay} leaves time to reach ${laterRace.long_run_km} km.`}
            </p>
            {laterRace === undefined && <Skeleton className="mt-3 h-8 w-48" />}
            {laterRace && (
                <div className="mt-3 flex flex-wrap gap-2">
                    <PillButton
                        tone="horizon"
                        size="xs"
                        onClick={() => onLaterRace(laterRace.race_date)}
                    >
                        race on {laterDay}
                    </PillButton>
                    <PillButton tone="ghost" size="xs" onClick={onKeep}>
                        keep {formatNaiveMonthDayId(race.race_date)}
                    </PillButton>
                </div>
            )}
        </Card>
    );
}

import type { LaterRace, LongestRunShortfall } from '@/types/inertia';

import Eyebrow from '@/components/ui/Eyebrow';
import PillButton from '@/components/ui/PillButton';
import Skeleton from '@/components/ui/Skeleton';
import { cn } from '@/lib/cn';
import { formatNaiveMonthDayId } from '@/lib/pace';
import { raceKmLabel } from '@/lib/raceGoal';

interface LongestRunCardProps {
    longestRun: LongestRunShortfall;
    /** Undefined while it is looked for; null when there is none to offer. */
    laterRace: LaterRace | null | undefined;
    race: { race_date: string; distance_m: number };
    onLaterRace: (raceDate: string) => void;
    onKeep: () => void;
    className?: string;
}

/** How far the longest run gets before race day when that is short of the race, and the race day that would let it get there. */
export default function LongestRunCard({
    longestRun,
    laterRace,
    race,
    onLaterRace,
    onKeep,
    className,
}: Readonly<LongestRunCardProps>) {
    const { km, tapering } = longestRun;
    const laterDay = laterRace && formatNaiveMonthDayId(laterRace.race_date);

    return (
        <section
            aria-label="longest run before race day"
            className={cn(
                'rounded-lg border border-border bg-card p-4',
                className,
            )}
        >
            <Eyebrow as="h2" token="micro" tone="ink-2">
                Longest run before race day
            </Eyebrow>
            <p className="mt-1 flex flex-wrap items-baseline gap-x-2 font-mono tabular-nums">
                <span className="text-headline-xs font-extrabold text-foreground">
                    {km} km
                </span>
                <span className="text-xs text-text-2">
                    of {raceKmLabel(race.distance_m)}
                </span>
            </p>
            <p className="mt-2 text-xs leading-relaxed text-text-2">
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
        </section>
    );
}

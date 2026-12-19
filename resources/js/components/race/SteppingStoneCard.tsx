import type { RaceAmbition } from '@/types/inertia';

import Eyebrow from '@/components/ui/Eyebrow';
import PillButton from '@/components/ui/PillButton';
import { cn } from '@/lib/cn';
import { formatDurationHMS, formatPace } from '@/lib/pace';

interface SteppingStoneCardProps {
    ambition: RaceAmbition;
    /** The athlete keeps their target, or race week is here: the facts without the offer. */
    settled: boolean;
    /** Left out when another card already offers a later race. */
    onLaterRace?: () => void;
    onAim: (goalTimeSec: number) => void;
    onKeep: () => void;
    className?: string;
}

/**
 * The stepping stone of an unsupported or ambitious goal: the edge of on track, where its goal-pace
 * work runs. An unsupported one also says what race day does, and offers this time or a later race.
 */
export default function SteppingStoneCard({
    ambition,
    settled,
    onLaterRace,
    onAim,
    onKeep,
    className,
}: Readonly<SteppingStoneCardProps>) {
    const timeSec = ambition.stepping_stone_time_sec;
    const paceSec = ambition.stepping_stone_pace_sec_per_km;
    if (timeSec === null || paceSec === null) {
        return null;
    }
    const target = formatDurationHMS(ambition.target_time_sec);
    const offering = ambition.state === 'unsupported' && !settled;

    return (
        <section
            aria-label="stepping stone"
            className={cn(
                'rounded-lg border border-border bg-card p-4',
                className,
            )}
        >
            <Eyebrow as="h2" token="micro" tone="ink-2">
                Stepping stone
            </Eyebrow>
            <p className="mt-1 flex flex-wrap items-baseline gap-x-2 font-mono tabular-nums">
                <span className="text-headline-xs font-extrabold text-foreground">
                    {formatDurationHMS(timeSec)}
                </span>
                <span className="text-xs text-text-2">
                    {formatPace(paceSec)}/km
                </span>
            </p>
            <p className="mt-2 text-xs leading-relaxed text-text-2">
                {ambition.state === 'ambitious'
                    ? '3% faster than your supported time: where your race-pace work runs.'
                    : `training uses paces you can hold, with race-pace work at this pace. race day still runs at your ${target}${offering ? ', unless you change it' : ''}.`}
            </p>
            {offering && (
                <div className="mt-3 flex flex-wrap gap-2">
                    <PillButton
                        tone="horizon"
                        size="xs"
                        onClick={() => onAim(timeSec)}
                    >
                        aim for {formatDurationHMS(timeSec)}
                    </PillButton>
                    {onLaterRace && (
                        <PillButton
                            tone="muted"
                            size="xs"
                            onClick={onLaterRace}
                        >
                            pick a later race
                        </PillButton>
                    )}
                    <PillButton tone="ghost" size="xs" onClick={onKeep}>
                        keep {target}
                    </PillButton>
                </div>
            )}
        </section>
    );
}

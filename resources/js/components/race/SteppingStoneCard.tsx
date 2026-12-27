import type { RaceAmbition } from '@/types/inertia';

import FoldCard from '@/components/ui/FoldCard';
import PillButton from '@/components/ui/PillButton';
import { formatDurationHMS, formatPace } from '@/lib/pace';

interface SteppingStoneCardProps {
    ambition: RaceAmbition;
    /** The athlete keeps their target, or race week is here: the facts without the offer. */
    settled: boolean;
    /** Left out when another card already offers a later race. */
    onLaterRace?: () => void;
    onAim: (goalTimeSec: number) => void;
    onKeep: () => void;
}

/**
 * The stepping stone of an unsupported or ambitious goal: the edge of on track. Its race-pace work runs
 * here or at threshold pace, whichever is faster. An unsupported one also says what race day does, and offers this time or a later race.
 */
export default function SteppingStoneCard({
    ambition,
    settled,
    onLaterRace,
    onAim,
    onKeep,
}: Readonly<SteppingStoneCardProps>) {
    const timeSec = ambition.stepping_stone_time_sec;
    const paceSec = ambition.stepping_stone_pace_sec_per_km;
    if (timeSec === null || paceSec === null) {
        return null;
    }
    const target = formatDurationHMS(ambition.target_time_sec);
    const offering = ambition.state === 'unsupported' && !settled;

    return (
        <FoldCard
            title={`stepping stone ${formatDurationHMS(timeSec)}`}
            detail={
                offering
                    ? 'a nearer target your runs can reach first'
                    : `race-pace work runs at ${formatPace(paceSec)}/km`
            }
        >
            <p className="type-body text-text-2">
                {ambition.state === 'ambitious'
                    ? '3% faster than your supported time: the next step to your goal.'
                    : `training uses paces you can hold, with race-pace work at ${formatPace(paceSec)}/km. race day still runs at your ${target}${offering ? ', unless you change it' : ''}.`}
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
        </FoldCard>
    );
}

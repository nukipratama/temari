import type { RacePacing } from '@/types/inertia';

import PacingSetter from '@/components/pacing/PacingSetter';
import PacingSplits from '@/components/pacing/PacingSplits';
import FoldCard from '@/components/ui/FoldCard';
import { formatPace } from '@/lib/pace';

/** How the goal time is spread over the km: set through race day, then fixed. */
export default function RacePacingCard({
    raceId,
    pacing,
    raceDay,
}: Readonly<{ raceId: number; pacing: RacePacing; raceDay: boolean }>) {
    const splits = pacing.by_position[String(pacing.position)] ?? [];
    const first = splits[0];
    const last = splits.at(-1);

    return (
        <FoldCard
            title="pacing per km"
            detail={
                first &&
                last &&
                `first km ${formatPace(first.pace_sec_per_km)}, last km ${formatPace(last.pace_sec_per_km)}`
            }
            defaultOpen={raceDay}
        >
            <p className="type-body text-text-2">
                {pacing.editable
                    ? 'how your goal time is spread over each km.'
                    : 'fixed now the race is over.'}
            </p>
            {pacing.editable ? (
                <PacingSetter
                    position={pacing.position}
                    byPosition={pacing.by_position}
                    url={`/race/${raceId}/pacing`}
                    only={['pacing', 'flash']}
                    className="mt-3"
                />
            ) : (
                <PacingSplits
                    position={pacing.position}
                    splits={splits}
                    className="mt-3"
                />
            )}
        </FoldCard>
    );
}

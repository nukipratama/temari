import type { RacePacing } from '@/types/inertia';

import PacingSetter from '@/components/pacing/PacingSetter';
import PacingSplits from '@/components/pacing/PacingSplits';
import Eyebrow from '@/components/ui/Eyebrow';
import { cn } from '@/lib/cn';

interface RacePacingCardProps {
    raceId: number;
    pacing: RacePacing;
    className?: string;
}

/** How the goal time is spread over the km: set through race day, then fixed. */
export default function RacePacingCard({
    raceId,
    pacing,
    className,
}: Readonly<RacePacingCardProps>) {
    return (
        <section
            aria-label="pacing"
            className={cn(
                'rounded-lg border border-border bg-card p-4',
                className,
            )}
        >
            <Eyebrow as="h2" token="micro" tone="ink-2">
                pacing
            </Eyebrow>
            <p className="mt-1 text-xs leading-relaxed text-text-2">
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
                    splits={pacing.by_position[String(pacing.position)] ?? []}
                    className="mt-3"
                />
            )}
        </section>
    );
}

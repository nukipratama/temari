import type { PlannedSplit } from '@/types/inertia';

import { cn } from '@/lib/cn';
import { formatPace } from '@/lib/pace';
import { evenPace, speedShare, splitEndLabel } from '@/lib/pacing';

const MIN_BAR_PCT = 20;

/** One cell per km, the last the partial km: a bar as tall as the km is fast, over its target pace. */
export default function PacingSplitStrip({
    splits,
    className,
}: Readonly<{ splits: readonly PlannedSplit[]; className?: string }>) {
    const even = evenPace(splits);

    return (
        <ol
            aria-label="target pace per km"
            className={cn(
                'grid grid-cols-[repeat(auto-fit,minmax(2.75rem,1fr))] gap-x-1 gap-y-2',
                className,
            )}
        >
            {splits.map((split) => {
                const end = splitEndLabel(split, splits);
                const height =
                    MIN_BAR_PCT +
                    (100 - MIN_BAR_PCT) *
                        speedShare(split.pace_sec_per_km, even);

                return (
                    <li
                        key={split.km}
                        aria-label={`km ${end}, ${formatPace(split.pace_sec_per_km)}/km`}
                        className="flex flex-col items-center"
                    >
                        <span
                            className="flex h-12 w-full items-end"
                            aria-hidden
                        >
                            <span
                                className="w-full rounded-t-xs bg-ember transition-[height] duration-150 motion-reduce:transition-none"
                                style={{ height: `${height}%` }}
                            />
                        </span>
                        <span
                            className="mt-1 font-mono text-xs font-semibold text-foreground tabular-nums"
                            aria-hidden
                        >
                            {formatPace(split.pace_sec_per_km)}
                        </span>
                        <span
                            className="text-label-micro text-text-3 tabular-nums"
                            aria-hidden
                        >
                            {end}
                        </span>
                    </li>
                );
            })}
        </ol>
    );
}

import type { PlannedSplit } from '@/types/inertia';

import PacingSplitStrip from '@/components/pacing/PacingSplitStrip';
import { cn } from '@/lib/cn';
import { directionLabel, halvesLabel, spreadLabel } from '@/lib/pacing';

/** A pacing plan to read, not change: its spread, its halves and every km's target pace. */
export default function PacingSplits({
    position,
    splits,
    className,
}: Readonly<{
    position: number;
    splits: readonly PlannedSplit[];
    className?: string;
}>) {
    return (
        <div className={className}>
            <p className="flex flex-wrap items-baseline gap-x-2">
                <span className="font-mono text-sm font-bold text-foreground tabular-nums">
                    {spreadLabel(position)}
                </span>
                {position !== 0 && (
                    <span className="text-xs text-text-2">
                        {directionLabel(position)}
                    </span>
                )}
            </p>
            <PacingHalves splits={splits} className="mt-1" />
            <PacingSplitStrip splits={splits} className="mt-3" />
        </div>
    );
}

export function PacingHalves({
    splits,
    className,
}: Readonly<{ splits: readonly PlannedSplit[]; className?: string }>) {
    return (
        <p className={cn('flex items-baseline gap-2', className)}>
            <span className="text-label-micro text-text-3">halves</span>
            <span className="font-mono text-xs text-text-2 tabular-nums">
                {halvesLabel(splits)}
            </span>
        </p>
    );
}

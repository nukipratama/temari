import { cn } from '@/lib/cn';
import { formatDurationHMS } from '@/lib/pace';
import { splitEndLabel } from '@/lib/pacing';

/** One km of a run against its pacing plan, measured from the run's start. */
export interface SplitReview {
    km: number;
    distance_m: number;
    planned_sec: number;
    actual_sec: number;
}

function differenceLabel(seconds: number): string {
    if (seconds === 0) {
        return '±0 s';
    }

    return `${seconds < 0 ? '−' : '+'}${Math.abs(seconds)} s`;
}

/** Review R1: every km's planned and actual split and the seconds between, coloured ahead or behind. */
export default function PacingReviewStrip({
    splits,
    className,
}: Readonly<{ splits: readonly SplitReview[]; className?: string }>) {
    return (
        <div className={className}>
            <p className="flex items-baseline gap-3 text-label-micro">
                <span className="text-text-3">planned · ran</span>
                <span className="text-leaf-ink">ahead</span>
                <span className="text-ember-ink">behind</span>
            </p>
            <ol
                aria-label="planned and actual split per km"
                className="mt-2 grid grid-cols-[repeat(auto-fill,minmax(3.5rem,1fr))] gap-1.5"
            >
                {splits.map((split) => {
                    const difference = split.actual_sec - split.planned_sec;
                    const end = splitEndLabel(split, splits);
                    const verdict =
                        difference < 0
                            ? 'ahead'
                            : difference > 0
                              ? 'behind'
                              : 'on plan';

                    return (
                        <li
                            key={split.km}
                            aria-label={`km ${end}: planned ${formatDurationHMS(split.planned_sec)}, ran ${formatDurationHMS(split.actual_sec)}, ${differenceLabel(difference)} ${verdict}`}
                            className="flex flex-col items-center overflow-hidden rounded-sm bg-secondary pb-1.5"
                        >
                            <span
                                className={cn(
                                    'h-1 w-full',
                                    difference < 0 && 'bg-leaf',
                                    difference > 0 && 'bg-ember',
                                    difference === 0 && 'bg-border-strong',
                                )}
                                aria-hidden
                            />
                            <span
                                className="mt-1 text-label-micro text-text-3 tabular-nums"
                                aria-hidden
                            >
                                {end}
                            </span>
                            <span
                                className="font-mono text-xs text-text-2 tabular-nums"
                                aria-hidden
                            >
                                {formatDurationHMS(split.planned_sec)}
                            </span>
                            <span
                                className="font-mono text-xs font-semibold text-foreground tabular-nums"
                                aria-hidden
                            >
                                {formatDurationHMS(split.actual_sec)}
                            </span>
                            <span
                                className={cn(
                                    'font-mono text-xs font-bold tabular-nums',
                                    difference < 0 && 'text-leaf-ink',
                                    difference > 0 && 'text-ember-ink',
                                    difference === 0 && 'text-text-3',
                                )}
                                aria-hidden
                            >
                                {differenceLabel(difference)}
                            </span>
                        </li>
                    );
                })}
            </ol>
        </div>
    );
}

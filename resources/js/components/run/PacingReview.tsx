import type { RunPacingReview } from '@/types/inertia';

import PacingReviewStrip from '@/components/pacing/PacingReviewStrip';
import Eyebrow from '@/components/ui/Eyebrow';
import { directionLabel, spreadLabel } from '@/lib/pacing';

/** A race or time-trial day's run against the pacing plan, one cell per km. */
export default function PacingReview({
    review,
    className,
}: Readonly<{ review: RunPacingReview; className?: string }>) {
    return (
        <section className={className}>
            <Eyebrow as="h2" token="small" tone="ink-2">
                pacing plan vs run
            </Eyebrow>
            <p className="mt-0.5 flex flex-wrap items-baseline gap-x-2">
                <span className="font-mono text-sm font-bold text-foreground tabular-nums">
                    {spreadLabel(review.position)}
                </span>
                {review.position !== 0 && (
                    <span className="text-xs text-text-2">
                        {directionLabel(review.position)}
                    </span>
                )}
            </p>
            <PacingReviewStrip splits={review.splits} className="mt-3" />
        </section>
    );
}

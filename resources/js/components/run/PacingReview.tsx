import type { RunPacingReview } from '@/types/inertia';

import PacingReviewStrip from '@/components/pacing/PacingReviewStrip';
import FoldCard from '@/components/ui/FoldCard';
import { pacingValueText } from '@/lib/pacing';

/** A race or time-trial day's run against the pacing plan, one cell per km. */
export default function PacingReview({
    review,
}: Readonly<{ review: RunPacingReview }>) {
    const { position, splits } = review;

    return (
        <FoldCard
            title="pacing plan vs run"
            detail={pacingValueText(position)}
            findable
        >
            <PacingReviewStrip splits={splits} />
        </FoldCard>
    );
}

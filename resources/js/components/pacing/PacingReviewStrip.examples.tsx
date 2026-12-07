import { TEN_K_PACING } from '@/components/catalogue/fixtures';
import PacingReviewStrip from '@/components/pacing/PacingReviewStrip';
import { type CatalogueEntry } from '@/lib/catalogue';

const RAN_SEC = [361, 364, 367, 369, 371, 368, 366, 362, 360, 352];

const REVIEW = (TEN_K_PACING['-1'] ?? []).map((split, index) => ({
    km: split.km,
    distance_m: split.distance_m,
    planned_sec: split.time_sec,
    actual_sec: RAN_SEC[index] ?? split.time_sec,
}));

export default {
    name: 'PacingReviewStrip',
    description:
        "Review R1: every km's planned split, the split run and the seconds between, measured from the run's start and coloured ahead (faster than planned) or behind.",
    usage: `<PacingReviewStrip splits={review} />`,
    states: [
        {
            name: 'a 10K run against its plan',
            render: () => (
                <div className="max-w-md">
                    <PacingReviewStrip splits={REVIEW} />
                </div>
            ),
        },
    ],
} satisfies CatalogueEntry;

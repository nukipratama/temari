import { TEN_K_PACING } from '@/components/catalogue/fixtures';
import PacingSplits, { PacingHalves } from '@/components/pacing/PacingSplits';
import { type CatalogueEntry } from '@/lib/catalogue';

const SPLITS = TEN_K_PACING['-1'] ?? [];

export default {
    name: 'PacingSplits',
    description:
        "A pacing plan to read: the spread and its direction, the halves, and every km's target pace. Race day and a trial or race that can no longer change show this in place of the setter.",
    usage: `<PacingSplits position={pacing.position} splits={pacing.splits} />`,
    states: [
        {
            name: 'race day, a 61:00 10K',
            render: () => (
                <div className="max-w-md">
                    <PacingSplits position={-1} splits={SPLITS} />
                </div>
            ),
        },
        {
            name: 'halves alone',
            render: () => <PacingHalves splits={SPLITS} />,
        },
    ],
} satisfies CatalogueEntry;

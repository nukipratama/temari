import type { WeeklySnapshotWithRecap } from '@/types/inertia';

import EffortHero from '@/components/temari/EffortHero';
import { formStatusWord } from '@/lib/formStatus';
import { isoDateLocal, mondayOf, useTodayIso } from '@/lib/pace';
import {
    runsLabel,
    weekTotals,
    type WeekBucket,
} from '@/pages/Activities/weekBuckets';

/** The newest week on the page as its hero: the km, the runs and the load. */
export default function WeekHero({
    bucket,
    snapshot,
}: Readonly<{
    bucket: WeekBucket;
    snapshot: WeeklySnapshotWithRecap | null;
}>) {
    const thisWeek = isoDateLocal(mondayOf(useTodayIso()));
    const { runs, km } = weekTotals(bucket, snapshot);

    return (
        <EffortHero
            tone="unknown"
            gauge={false}
            heading={
                <h1 className="type-body font-bold">
                    {bucket.weekStart === thisWeek ? 'this week' : bucket.label}
                </h1>
            }
            figure={km.toFixed(1)}
            unit="km"
            facts={[
                runsLabel(runs),
                ...(snapshot?.form_status
                    ? [`load ${formStatusWord(snapshot.form_status)}`]
                    : []),
            ]}
        />
    );
}

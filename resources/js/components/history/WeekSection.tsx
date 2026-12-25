import { memo } from 'react';

import type { WeeklySnapshotWithRecap } from '@/types/inertia';

import RunListRow from '@/components/run/RunListRow';
import { Card } from '@/components/ui/card';
import {
    runsLabel,
    weekTotals,
    type WeekBucket,
} from '@/pages/Activities/weekBuckets';

import RecapCard from './RecapCard';
import WeeklyStatLine, {
    hasFlaggedMetric,
    weekFallback,
    weekHeadline,
} from './WeeklyStatLine';

const RELOAD_PROPS = ['weeklySnapshots'];

interface WeekSectionProps {
    bucket: WeekBucket;
    snapshot: WeeklySnapshotWithRecap | null;
    /** The page's hero already names this week and its totals. */
    inHero?: boolean;
    /** The visitor came for this week's recap. */
    recapOpen?: boolean;
}

/** One week of runs: its totals, Temari's recap behind a tap, then the runs. */
const WeekSection = memo(function WeekSection({
    bucket,
    snapshot,
    inHero = false,
    recapOpen = false,
}: Readonly<WeekSectionProps>) {
    const { runs, km } = weekTotals(bucket, snapshot);

    return (
        <section className="flex flex-col gap-3">
            {!inHero && (
                <div className="flex flex-wrap items-baseline justify-between gap-x-3 px-1">
                    <h2 className="type-title whitespace-nowrap">
                        {bucket.label}
                    </h2>
                    <p className="type-label whitespace-nowrap text-text-2">
                        {km.toFixed(1)} km · {runsLabel(runs)}
                    </p>
                </div>
            )}

            {snapshot && hasRecap(snapshot) && (
                <RecapCard
                    title={
                        snapshot.is_current_week
                            ? 'how the week is going'
                            : 'how the week went'
                    }
                    detail={weekHeadline(snapshot)}
                    defaultOpen={recapOpen}
                    analysis={snapshot.recap_analysis}
                    fallback={weekFallback(snapshot)}
                    awaitingSchedule={snapshot.is_current_week}
                    isChainHead={snapshot.is_chain_head}
                    inertiaReloadProps={RELOAD_PROPS}
                    stats={<WeeklyStatLine snapshot={snapshot} />}
                />
            )}

            <Card
                render={<ul />}
                padding="none"
                className="divide-y divide-border px-(--pad-card) py-1.5"
            >
                {bucket.runs.map((activity) => (
                    <li key={activity.id}>
                        <RunListRow detail={activity.detail} />
                    </li>
                ))}
            </Card>
        </section>
    );
});

export default WeekSection;

/** The running week has nothing to open until it closes, unless a number needs attention. */
function hasRecap(snapshot: WeeklySnapshotWithRecap): boolean {
    return (
        !snapshot.is_current_week ||
        snapshot.recap_analysis.status === 'done' ||
        hasFlaggedMetric(snapshot)
    );
}

import { memo } from 'react';

import type { Mood, WeeklySnapshotWithRecap } from '@/types/inertia';

import RunListRow, { type RunNote } from '@/components/run/RunListRow';
import Eyebrow from '@/components/ui/Eyebrow';
import { useCountUp } from '@/hooks/useCountUp';
import { formStatusLabel } from '@/lib/formStatus';
import { dominantMood } from '@/lib/mood';
import { type WeekBucket } from '@/pages/Activities/weekBuckets';

import RecapCard from './RecapCard';
import WeeklyStatLine from './WeeklyStatLine';

interface WeekSectionProps {
    bucket: WeekBucket;
    snapshot: WeeklySnapshotWithRecap | null;
    notes: Record<number, RunNote>;
    moods: Record<number, Mood>;
}

const WeekSection = memo(function WeekSection({
    bucket,
    snapshot,
    notes,
    moods,
}: Readonly<WeekSectionProps>) {
    const useSnapshotTotals = snapshot !== null && !snapshot.is_current_week;
    const runCount =
        useSnapshotTotals && snapshot.runs !== null
            ? snapshot.runs
            : bucket.runs.length;
    const totalKm =
        useSnapshotTotals && snapshot.distance_km !== null
            ? snapshot.distance_km
            : bucket.totalKm;
    const weekTrimp =
        useSnapshotTotals && snapshot.weekly_trimp !== null
            ? snapshot.weekly_trimp
            : bucket.totalTrimp;

    const countedRunCount = useCountUp(runCount);
    const countedTotalKm = useCountUp(totalKm);
    const countedTrimp = useCountUp(weekTrimp ?? 0);

    const weekMood = dominantMood(
        bucket.runs.map((activity) => moods[activity.id] ?? null),
    );

    return (
        <div>
            <div className="mb-2.5 flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5 px-0.5">
                <Eyebrow
                    kind="caption"
                    as="h2"
                    token="small"
                    className="whitespace-nowrap text-foreground"
                >
                    {bucket.label}
                </Eyebrow>
                <div className="ml-auto font-mono text-xs leading-[1.2] whitespace-nowrap tabular-nums text-text-3">
                    {Math.round(countedRunCount)} run
                    {Math.round(countedRunCount) === 1 ? '' : 's'} ·{' '}
                    {countedTotalKm.toFixed(1)} km ·{' '}
                    {weekTrimp === null
                        ? '— TRIMP'
                        : `${Math.round(countedTrimp)} TRIMP`}
                </div>
            </div>

            {snapshot && (
                <RecapCard
                    mood={weekMood}
                    analysis={snapshot.recap_analysis}
                    fallback={ruleBasedFallback(snapshot)}
                    awaitingSchedule={snapshot.is_current_week}
                    isChainHead={snapshot.is_chain_head}
                    chips={<WeeklyStatLine snapshot={snapshot} />}
                    className="mb-2.5"
                />
            )}

            <div className="divide-y divide-dashed divide-border">
                {bucket.runs.map((activity) => (
                    <div key={activity.id}>
                        <RunListRow
                            detail={activity.detail}
                            note={notes[activity.id] ?? null}
                            mood={moods[activity.id] ?? null}
                            runCard={activity.run_card ?? null}
                        />
                    </div>
                ))}
            </div>
        </div>
    );
});

export default WeekSection;

function ruleBasedFallback(snap: WeeklySnapshotWithRecap): string {
    const parts: string[] = [];
    if (snap.runs !== null && snap.distance_km !== null) {
        parts.push(
            `you ran ${snap.runs}x this week for ${snap.distance_km.toFixed(1)} km.`,
        );
    }
    if (snap.form !== null && snap.form_status) {
        const formLabel = formStatusLabel(snap.form_status);
        parts.push(
            `load balance ${snap.form >= 0 ? '+' : ''}${snap.form.toFixed(1)}, ${formLabel.toLowerCase()}.`,
        );
    }
    if (parts.length === 0) {
        return 'no data for this week yet, hang tight.';
    }
    return parts
        .map((part) =>
            parts.length > 1
                ? part.charAt(0).toUpperCase() + part.slice(1)
                : part,
        )
        .join(' ');
}

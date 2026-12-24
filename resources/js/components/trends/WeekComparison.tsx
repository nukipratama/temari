import type { WeekComparison as WeekComparisonPayload } from '@/types/inertia';

import { Card } from '@/components/ui/card';
import { StatDelta } from '@/components/ui/StatTile';
import { weekdayLabel } from '@/lib/plan';

function runsLine(runs: number, lastWeek: number | null): string {
    const count = `${runs} ${runs === 1 ? 'run' : 'runs'}`;
    if (lastWeek === null) {
        return count;
    }
    const change = runs - lastWeek;
    if (change === 0) {
        return `${count}, the same`;
    }

    return `${count}, ${Math.abs(change)} ${change > 0 ? 'more' : 'fewer'}`;
}

/** This week's km and runs so far, against last week through the same weekday. */
export default function WeekComparison({
    weekComparison,
}: Readonly<{ weekComparison: WeekComparisonPayload }>) {
    const {
        this_week_km: km,
        last_week_km: lastKm,
        this_week_runs: runs,
        last_week_runs: lastRuns,
        date_ranges: dates,
    } = weekComparison;

    return (
        <Card>
            <h2 className="type-title">this week so far</h2>
            <div className="mt-3 flex flex-wrap items-end justify-between gap-x-3 gap-y-2">
                <p className="type-figure flex-none whitespace-nowrap">
                    {km === null ? '—' : km.toFixed(1)}
                    {km !== null && (
                        <span className="type-title ml-1"> km</span>
                    )}
                </p>
                <ul className="type-label min-w-0 flex-1 basis-36 text-right text-text-2">
                    {km !== null && lastKm !== null && (
                        <li>
                            <StatDelta value={km - lastKm} unit=" km" /> on last
                            week by{' '}
                            {weekdayLabel(dates.this_week.end).toLowerCase()}
                        </li>
                    )}
                    {runs !== null && <li>{runsLine(runs, lastRuns)}</li>}
                </ul>
            </div>
        </Card>
    );
}

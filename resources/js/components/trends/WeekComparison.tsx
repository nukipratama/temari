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

/** "last week: 32.4 km in 4 runs by sun.", for a week with no runs yet. */
function lastWeekLine(km: number, runs: number, weekday: string): string {
    return `last week: ${km.toFixed(1)} km in ${runs} ${runs === 1 ? 'run' : 'runs'} by ${weekday}.`;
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

    if (!runs) {
        return (
            <Card>
                <h2 className="type-title">this week so far</h2>
                <p className="type-body mt-3">no runs yet.</p>
                {lastKm !== null && !!lastRuns && (
                    <p className="type-label mt-0.5 text-text-2">
                        {lastWeekLine(
                            lastKm,
                            lastRuns,
                            weekdayLabel(dates.this_week.end),
                        )}
                    </p>
                )}
            </Card>
        );
    }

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
                            week by {weekdayLabel(dates.this_week.end)}
                        </li>
                    )}
                    <li>{runsLine(runs, lastRuns)}</li>
                </ul>
            </div>
        </Card>
    );
}

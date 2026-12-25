import type {
    Activity,
    ActivityDetail,
    WeeklySnapshotWithRecap,
} from '@/types/inertia';

import { isoDateLocal, mondayOf, sundayOf, weekRangeLabel } from '@/lib/pace';

export type RunWithDetail = Pick<Activity, 'id'> & { detail: ActivityDetail };

export interface WeekBucket {
    weekStart: string;
    /** ISO date string for the Sunday of this week — matches WeeklySnapshot.week_ending. */
    weekEnding: string;
    label: string;
    runs: RunWithDetail[];
    totalKm: number;
}

/**
 * Bucket activities by ISO week (Monday-start). Activities without a
 * start_date_local fall into a single "no date" bucket at the end.
 */
export function groupByWeek(rows: ReadonlyArray<RunWithDetail>): WeekBucket[] {
    const byKey = new Map<string, WeekBucket>();
    const ordered: string[] = [];
    const orphans: RunWithDetail[] = [];

    for (const row of rows) {
        if (!row.detail) continue;
        const iso = row.detail.start_date_local;
        if (iso === null) {
            orphans.push(row);
            continue;
        }
        const monday = mondayOf(iso);
        const key = isoDateLocal(monday);
        let bucket = byKey.get(key);
        if (!bucket) {
            bucket = {
                weekStart: key,
                weekEnding: isoDateLocal(sundayOf(monday)),
                label: weekRangeLabel(key),
                runs: [],
                totalKm: 0,
            };
            byKey.set(key, bucket);
            ordered.push(key);
        }
        bucket.runs.push(row);
        if (row.detail.distance !== null)
            bucket.totalKm += row.detail.distance / 1000;
    }

    const buckets = ordered.map((k) => byKey.get(k)!);

    if (orphans.length > 0) {
        buckets.push({
            weekStart: 'orphans',
            weekEnding: 'orphans',
            label: 'no date',
            runs: orphans,
            totalKm: orphans.reduce(
                (acc, r) => acc + (r.detail.distance ?? 0) / 1000,
                0,
            ),
        });
    }

    return buckets;
}

/** Weekly snapshots keyed by their week-ending date (YYYY-MM-DD). */
export function snapshotsByWeekEnding(
    snapshots: ReadonlyArray<WeeklySnapshotWithRecap>,
): Map<string, WeeklySnapshotWithRecap> {
    const map = new Map<string, WeeklySnapshotWithRecap>();
    for (const snap of snapshots) map.set(snap.week_ending.slice(0, 10), snap);
    return map;
}

/**
 * What a week added up to. A closed week reads its snapshot, since the page may
 * hold only some of its runs; the running week counts the runs themselves.
 */
export function weekTotals(
    bucket: WeekBucket,
    snapshot: WeeklySnapshotWithRecap | null,
): { runs: number; km: number } {
    const closed = snapshot?.is_current_week === false ? snapshot : null;

    return {
        runs: closed?.runs ?? bucket.runs.length,
        km: closed?.distance_km ?? bucket.totalKm,
    };
}

export const runsLabel = (runs: number): string =>
    `${runs} run${runs === 1 ? '' : 's'}`;

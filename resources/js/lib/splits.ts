import type { StreamSummaryLap } from '@/types/inertia';

import { parsePaceSec } from '@/lib/pace';

/** Any row a pace bar is drawn for — a per-km split or a watch lap. */
interface PaceRow {
    pace: string;
}

export function paceSecOf(row: PaceRow): number | null {
    const sec = parsePaceSec(row.pace);
    return Number.isFinite(sec) ? sec : null;
}

/** The two anchors `computeBarWidth` scales a row set against. Both null when
 *  no row carries a parseable pace, which collapses every bar to neutral. */
export function paceScale(rows: readonly PaceRow[]): {
    fastest: number | null;
    slowest: number | null;
} {
    const paces = rows
        .map((row) => paceSecOf(row))
        .filter((sec): sec is number => sec != null);
    if (paces.length === 0) return { fastest: null, slowest: null };
    return { fastest: Math.min(...paces), slowest: Math.max(...paces) };
}

// Per-km spread (seconds) at which the bar-width band reaches its full 50-point swing.
export const FULL_SPREAD_SEC = 30;

export function computeBarWidth(
    sec: number | null,
    fastest: number | null,
    slowest: number | null,
): number {
    if (
        sec == null ||
        fastest == null ||
        slowest == null ||
        slowest === fastest
    )
        return 60;
    // Faster pace = wider bar, anchored at 90% for the fastest km. The band amplitude
    // scales with the ABSOLUTE split spread, so a run where every km is within a second
    // or two renders as near-equal full-width bars ("consistent") instead of a misleading
    // 40→90 swing that contradicts the "pacing was very consistent" narration above it.
    const spread = slowest - fastest;
    const amplitude = Math.min(spread / FULL_SPREAD_SEC, 1) * 50;
    const t = (slowest - sec) / spread; // 0 (slowest) .. 1 (fastest)
    return Math.round(90 - (1 - t) * amplitude);
}

/** `KmSplitBuilder::KM_GRID_TOLERANCE_M`: how far off 1000 m a lap can sit and still be one km. */
const KM_GRID_TOLERANCE_M = 5;

/**
 * Whether the watch's laps only repeat the km splits: one lap per km at the
 * same pace, and at most one short lap where the run ended.
 */
export function lapsMatchSplits(
    laps: readonly StreamSummaryLap[],
    kms: readonly PaceRow[],
): boolean {
    const last = laps.length - 1;

    return (
        laps.length > 0 &&
        laps.length - kms.length <= 1 &&
        kms.every((km, i) => laps[i]?.pace === km.pace) &&
        laps.every(({ distance_m }, i) => {
            const off = distance_m - 1000;
            const isKm = Math.abs(off) <= KM_GRID_TOLERANCE_M;

            return isKm ? i < kms.length : i === last && off < 0;
        })
    );
}

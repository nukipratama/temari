import type { StreamSummaryPartial } from '@/types/inertia';

import { arcPath } from '@/components/temari/TemariMascot';
import { projectPolyline } from '@/lib/route';
import { computeBarWidth, paceScale, paceSecOf } from '@/lib/splits';

/** The run's ring in its 100-unit box, drawn by the run page and the share prints. */
export const RING_R = 43;
export const RING_WIDTH = 8.5;
export const RING_ROUTE_WIDTH = 2.4;
export const SLOWEST_WIDTH = 5.5;
const FASTEST_WIDTH = 10.5;
/** Past this many kms the arcs are too short to read, so the ring runs unbroken. */
const MAX_KM_ARCS = 12;
/** The bare track between two arcs' round caps, in viewBox units. */
const GAP = 2.6;
/** A last part-km draws at least this share of a full arc, or its caps would swallow it. */
const MIN_PART_ARC = 0.6;
const ROUTE_BOX = 46;

interface KmPace {
    pace: string;
}

export interface KmArc {
    km: number;
    d: string;
    width: number;
}

function arcWidth(pace: string, rows: readonly KmPace[]): number {
    const { fastest, slowest } = paceScale(rows);
    const share = computeBarWidth(paceSecOf({ pace }), fastest, slowest);

    return (
        SLOWEST_WIDTH + ((share - 40) / 50) * (FASTEST_WIDTH - SLOWEST_WIDTH)
    );
}

/** One arc per km, a faster km thicker; none past {@link MAX_KM_ARCS} kms. */
export function kmArcs(
    rows: readonly KmPace[],
    partial: Pick<StreamSummaryPartial, 'pace' | 'distance_m'> | null,
): KmArc[] {
    if (rows.length > MAX_KM_ARCS) return [];
    const parts = rows.map((row) => ({ pace: row.pace, share: 1 }));
    if (partial !== null) {
        parts.push({
            pace: partial.pace,
            share: Math.max(partial.distance_m / 1000, MIN_PART_ARC),
        });
    }
    const total = parts.reduce((sum, part) => sum + part.share, 0);

    let from = 0;

    return parts.map(({ pace, share }, i) => {
        const width = arcWidth(pace, rows);
        const cap = (((width + GAP) / 2 / RING_R) * 180) / Math.PI;
        const start = from;
        const end = start + (share / total) * 360;
        from = end;

        return {
            km: i + 1,
            width,
            d: arcPath(
                [start + cap, Math.max(end - cap, start + cap + 0.1)],
                RING_R,
            ),
        };
    });
}

/** The route fitted inside the ring, or null when there is nothing to draw. */
export function ringRoute(polyline: string | null): string | null {
    const route = projectPolyline(polyline, ROUTE_BOX, ROUTE_BOX, 0);
    if (route === null) {
        return null;
    }
    const inset = 50 - ROUTE_BOX / 2;

    return `M${route.points
        .map(([x, y]) => `${(x + inset).toFixed(1)} ${(y + inset).toFixed(1)}`)
        .join('L')}`;
}

import type { HeroTone } from '@/lib/effort';
import type { StreamSummaryPartial, StreamSummaryPerKm } from '@/types/inertia';

import { GAUGE_FRAME_CLASS, RING_STROKES } from '@/components/temari/RingGauge';
import TemariMascot, {
    arcPath,
    type MascotPose,
} from '@/components/temari/TemariMascot';
import { cn } from '@/lib/cn';
import { projectPolyline } from '@/lib/route';
import { computeBarWidth, paceScale, paceSecOf } from '@/lib/splits';

const RING_R = 43;
const RING_WIDTH = 8.5;
const SLOWEST_WIDTH = 5.5;
const FASTEST_WIDTH = 10.5;
/** Past this many kms the arcs are too short to read, so the ring runs unbroken. */
const MAX_KM_ARCS = 12;
/** The bare track between two arcs' round caps, in viewBox units. */
const GAP = 2.6;
/** A last part-km draws at least this share of a full arc, or its caps would swallow it. */
const MIN_PART_ARC = 0.6;
const ROUTE_BOX = 46;

interface KmArc {
    km: number;
    d: string;
    width: number;
}

function arcWidth(pace: string, rows: readonly StreamSummaryPerKm[]): number {
    const { fastest, slowest } = paceScale(rows);
    const share = computeBarWidth(paceSecOf({ pace }), fastest, slowest);

    return (
        SLOWEST_WIDTH + ((share - 40) / 50) * (FASTEST_WIDTH - SLOWEST_WIDTH)
    );
}

function kmArcs(
    rows: readonly StreamSummaryPerKm[],
    partial: StreamSummaryPartial | null,
): KmArc[] {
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

function routePath(polyline: string | null): string | null {
    const route = projectPolyline(polyline, ROUTE_BOX, ROUTE_BOX, 0);
    if (route === null) {
        return null;
    }
    const inset = 50 - ROUTE_BOX / 2;

    return `M${route.points
        .map(([x, y]) => `${(x + inset).toFixed(1)} ${(y + inset).toFixed(1)}`)
        .join('L')}`;
}

/**
 * The run as a gauge: one arc per km around its route, a faster km thicker, and
 * one unbroken ring on a long run. A run with no route shows Temari's face, and
 * one still being fetched a dotted ring. Decorative: the splits carry the numbers.
 */
export default function RunRing({
    tone,
    rows,
    partial = null,
    polyline,
    pose,
    waiting = false,
    className,
}: Readonly<{
    tone: HeroTone;
    rows: readonly StreamSummaryPerKm[];
    partial?: StreamSummaryPartial | null;
    polyline: string | null;
    pose: MascotPose;
    /** The splits are still being fetched. */
    waiting?: boolean;
    className?: string;
}>) {
    const strokes = RING_STROKES[tone];
    const arcs =
        waiting || rows.length > MAX_KM_ARCS ? [] : kmArcs(rows, partial);
    const route = routePath(polyline);
    const whole = !waiting && arcs.length === 0;

    return (
        <div aria-hidden="true" className={cn(GAUGE_FRAME_CLASS, className)}>
            <svg viewBox="0 0 100 100" className="size-full">
                <g fill="none" strokeLinecap="round" strokeWidth={RING_WIDTH}>
                    <circle
                        cx={50}
                        cy={50}
                        r={RING_R}
                        data-ring={
                            waiting ? 'waiting' : whole ? 'whole' : 'track'
                        }
                        className={whole ? strokes.day : strokes.track}
                        strokeWidth={
                            arcs.length > 0 ? SLOWEST_WIDTH : undefined
                        }
                        strokeDasharray={waiting ? '0.1 13.5' : undefined}
                    />
                    {arcs.map((arc) => (
                        <path
                            key={arc.km}
                            data-km={arc.km}
                            d={arc.d}
                            strokeWidth={arc.width}
                            className={strokes.day}
                        />
                    ))}
                    {route !== null && (
                        <path
                            data-route
                            d={route}
                            stroke="currentColor"
                            strokeWidth={2.4}
                            strokeLinejoin="round"
                        />
                    )}
                </g>
            </svg>
            {route === null && (
                <TemariMascot
                    pose={pose}
                    size={112}
                    faceOnly
                    color="currentColor"
                    className="absolute inset-1/4 size-1/2"
                />
            )}
        </div>
    );
}

import type { HeroTone } from '@/lib/effort';
import type { StreamSummaryPartial, StreamSummaryPerKm } from '@/types/inertia';

import { GAUGE_FRAME_CLASS, RING_STROKES } from '@/components/temari/RingGauge';
import TemariMascot, {
    type MascotPose,
} from '@/components/temari/TemariMascot';
import { cn } from '@/lib/cn';
import {
    kmArcs,
    RING_R,
    RING_ROUTE_WIDTH,
    RING_WIDTH,
    ringRoute,
    SLOWEST_WIDTH,
} from '@/lib/runRing';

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
    const arcs = waiting ? [] : kmArcs(rows, partial);
    const route = ringRoute(polyline);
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
                            strokeWidth={RING_ROUTE_WIDTH}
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

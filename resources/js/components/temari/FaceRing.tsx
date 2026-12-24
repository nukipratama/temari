import type { HeroTone } from '@/lib/effort';

import { GAUGE_FRAME_CLASS, RING_STROKES } from '@/components/temari/RingGauge';
import TemariMascot, {
    arcPath,
    type MascotPose,
} from '@/components/temari/TemariMascot';
import { cn } from '@/lib/cn';

const RING_R = 43;
const RING_WIDTH = 8.5;
const GAP = 2.6;
/** Half a round cap and half the gap to the next arc, in degrees. */
const CAP = (((RING_WIDTH + GAP) / 2 / RING_R) * 180) / Math.PI;
/** Every part keeps at least a dot, so a small one is still seen. */
const MIN_TURN = 2 * CAP + 0.1;

export interface RingPart {
    name: string;
    /** Its weight against the other parts. */
    share: number;
    color: string;
}

interface Arc extends RingPart {
    d: string;
}

function arcsOf(parts: readonly RingPart[]): Arc[] {
    const present = parts.filter((part) => part.share > 0);
    const total = present.reduce((sum, part) => sum + part.share, 0);
    const isDot = (part: RingPart) => (part.share / total) * 360 < MIN_TURN;
    const dots = present.filter(isDot);
    const rest = total - dots.reduce((sum, part) => sum + part.share, 0);
    const room = 360 - dots.length * MIN_TURN;

    let from = 0;

    return present.map((part) => {
        const turn = isDot(part) ? MIN_TURN : (part.share / rest) * room;
        const start = from;
        from += turn;

        return {
            ...part,
            d: arcPath([start + CAP, start + turn - CAP], RING_R),
        };
    });
}

/**
 * One ring around Temari's face, for a page with no day to fill: dotted with
 * nothing to show, whole once something is done, or split into colored parts.
 * Decorative: the caller prints the numbers.
 */
export default function FaceRing({
    tone,
    ring,
    pose = 'neutral',
    className,
}: Readonly<{
    /** The block it sits on, from {@link EFFORT_BLOCK_CLASS}. */
    tone: HeroTone;
    ring: 'dotted' | 'whole' | readonly RingPart[];
    pose?: MascotPose;
    className?: string;
}>) {
    const strokes = RING_STROKES[tone];

    return (
        <div aria-hidden="true" className={cn(GAUGE_FRAME_CLASS, className)}>
            <svg viewBox="0 0 100 100" className="size-full">
                <g fill="none" strokeLinecap="round" strokeWidth={RING_WIDTH}>
                    {typeof ring === 'string' ? (
                        <circle
                            cx={50}
                            cy={50}
                            r={RING_R}
                            data-ring={ring}
                            className={
                                ring === 'whole' ? strokes.day : strokes.track
                            }
                            strokeDasharray={
                                ring === 'dotted' ? '0.1 13.5' : undefined
                            }
                        />
                    ) : (
                        arcsOf(ring).map((arc) => (
                            <path
                                key={arc.name}
                                data-part={arc.name}
                                d={arc.d}
                                stroke={arc.color}
                            />
                        ))
                    )}
                </g>
            </svg>
            <TemariMascot
                pose={pose}
                size={136}
                faceOnly
                color="currentColor"
                className="absolute inset-[19%] size-[62%]"
            />
        </div>
    );
}

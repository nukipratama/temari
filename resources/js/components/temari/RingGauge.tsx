import type { HeroTone } from '@/lib/effort';

import TemariMascot, {
    arcPath,
    type MascotPose,
} from '@/components/temari/TemariMascot';
import { cn } from '@/lib/cn';

const DAY_R = 43;
const WEEK_R = 32;
const FULL_TURN = 359.9;

interface RingStrokes {
    track: string;
    day: string;
    week: string;
}

const ON_DARK_BLOCK: RingStrokes = {
    track: 'stroke-cream/17',
    day: 'stroke-horizon',
    week: 'stroke-cream',
};

const ON_LIGHT_BLOCK: RingStrokes = {
    track: 'stroke-sky/16',
    day: 'stroke-sky',
    week: 'stroke-sky/70',
};

export const RING_STROKES: Record<HeroTone, RingStrokes> = {
    easy: ON_DARK_BLOCK,
    steady: ON_LIGHT_BLOCK,
    hard: ON_DARK_BLOCK,
    rest: ON_DARK_BLOCK,
    unknown: ON_DARK_BLOCK,
    race: ON_LIGHT_BLOCK,
};

/** The square both gauges a hero can hold are drawn in. */
export const GAUGE_FRAME_CLASS = 'relative size-56 flex-none';

function Ring({
    r,
    share,
    stroke,
    track,
    name,
}: Readonly<{
    r: number;
    share: number | null;
    stroke: string;
    track: string;
    name: string;
}>) {
    const turn = Math.min(Math.max(share ?? 0, 0), 1) * FULL_TURN;

    return (
        <g data-ring={name}>
            <circle
                cx={50}
                cy={50}
                r={r}
                className={track}
                strokeDasharray={share === null ? '0.1 13.5' : undefined}
            />
            {turn > 0 && <path d={arcPath([0, turn], r)} className={stroke} />}
        </g>
    );
}

/**
 * Temari's two arcs as a gauge: the outer ring fills with today's distance, the
 * inner one with the week's, around the posed face. A null share has nothing to
 * fill and is drawn as a dotted track. Decorative: the caller prints the numbers.
 */
export default function RingGauge({
    tone,
    day,
    week,
    pose = 'neutral',
    className,
}: Readonly<{
    /** The block it sits on, from {@link EFFORT_BLOCK_CLASS}. */
    tone: HeroTone;
    day: number | null;
    week: number | null;
    pose?: MascotPose;
    className?: string;
}>) {
    const strokes = RING_STROKES[tone];

    return (
        <div aria-hidden="true" className={cn(GAUGE_FRAME_CLASS, className)}>
            <svg viewBox="0 0 100 100" className="size-full">
                <g fill="none" strokeLinecap="round" strokeWidth={8.5}>
                    <Ring
                        name="day"
                        r={DAY_R}
                        share={day}
                        stroke={strokes.day}
                        track={strokes.track}
                    />
                    <Ring
                        name="week"
                        r={WEEK_R}
                        share={week}
                        stroke={strokes.week}
                        track={strokes.track}
                    />
                </g>
            </svg>
            <TemariMascot
                pose={pose}
                size={112}
                faceOnly
                color="currentColor"
                className="absolute inset-1/4 size-1/2"
            />
        </div>
    );
}

import type { ReactNode } from 'react';

import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import type { MascotPose } from '@/components/temari/TemariMascot';
import type { HeroTone } from '@/lib/effort';

import RingGauge from '@/components/temari/RingGauge';
import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { EFFORT_BLOCK_CLASS } from '@/lib/effort';

const ON_DARK_ROW = 'bg-sky/25 text-cream';
const ON_LIGHT_ROW = 'bg-sky/12 text-sky';

const ROW_CLASS: Record<HeroTone, string> = {
    easy: ON_DARK_ROW,
    steady: ON_LIGHT_ROW,
    hard: ON_DARK_ROW,
    rest: ON_DARK_ROW,
    unknown: ON_DARK_ROW,
    race: ON_LIGHT_ROW,
};

export interface HeroRow {
    label: string;
    action: string;
    href: string;
}

interface EffortHeroProps {
    tone: HeroTone;
    /** Shares of today's and this week's distance, 0 to 1; null when there is none to fill. */
    day?: number | null;
    week?: number | null;
    pose?: MascotPose;
    /** False on a page whose figure leads by itself. */
    gauge?: boolean;
    /** The line above the figure, such as which day this is. */
    eyebrow?: ReactNode;
    /** The one big number, or a word on a day without one. */
    figure?: string;
    /** Up to three short lines beside the figure. */
    facts?: readonly string[];
    /** Temari's line; left out while she has nothing to say yet. */
    voice?: ReactNode;
    /** Something still open from another day, such as a missed session. */
    row?: HeroRow;
    /** The button that moves an empty state forward. */
    action?: ReactNode;
    className?: string;
}

/** The block a page opens with: the day's color, Temari as the gauge, one big figure and her line. */
export default function EffortHero({
    tone,
    day = null,
    week = null,
    pose,
    gauge = true,
    eyebrow,
    figure,
    facts = [],
    voice,
    row,
    action,
    className,
}: Readonly<EffortHeroProps>) {
    return (
        <section
            data-tone={tone}
            className={cn(
                'rounded-panel px-5 pt-4 pb-6',
                EFFORT_BLOCK_CLASS[tone],
                className,
            )}
        >
            {gauge && (
                <RingGauge
                    tone={tone}
                    day={day}
                    week={week}
                    pose={pose}
                    className="mx-auto"
                />
            )}
            {eyebrow && <div className="type-body font-bold">{eyebrow}</div>}
            {figure !== undefined && (
                <div className="mt-5 flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
                    <p className="type-hero">{figure}</p>
                    {facts.length > 0 && (
                        <ul className="type-body min-w-0 flex-1 basis-24 text-right font-bold break-words">
                            {facts.map((fact) => (
                                <li key={fact}>{fact}</li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
            {voice && <p className="type-voice mt-4 text-pretty">{voice}</p>}
            {row && (
                <Link
                    href={row.href}
                    className={cn(
                        'type-body pressable focus-ring-on-sky mt-4 flex min-h-11 items-center justify-between gap-3 rounded-md px-4 py-2.5 font-bold',
                        ROW_CLASS[tone],
                    )}
                >
                    {row.label}{' '}
                    <span className="inline-flex flex-none items-center gap-1">
                        {row.action}
                        <Icon
                            icon={ChevronRight}
                            width={16}
                            height={16}
                            aria-hidden
                        />
                    </span>
                </Link>
            )}
            {action && <div className="mt-4">{action}</div>}
        </section>
    );
}

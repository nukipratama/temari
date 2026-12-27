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
    /** What the block is about, above the gauge, where the figure alone does not say. */
    heading?: ReactNode;
    /** Shares of today's and this week's distance, 0 to 1; null when there is none to fill. */
    day?: number | null;
    week?: number | null;
    pose?: MascotPose;
    /** Drawn in place of the day and week rings; false leaves the figure to lead. */
    gauge?: ReactNode;
    /** The one big number, or a word on a day without one. */
    figure?: string;
    /** What a figure that is a measure counts, such as "km"; it never moves into the facts. */
    unit?: ReactNode;
    /** Up to three short lines beside the figure. */
    facts?: readonly string[];
    /** The facts are phrases, so they drop under the figure where they cannot fit beside it. */
    longFacts?: boolean;
    /** Temari's line; left out while there is nothing to say yet. */
    voice?: ReactNode;
    /** Something still open from another day, such as a missed session. */
    row?: HeroRow;
    /** The button that moves an empty state forward. */
    action?: ReactNode;
    className?: string;
}

/** The block a page opens with: the day's color, Temari as the gauge, one big figure and Temari's line. */
export default function EffortHero({
    tone,
    heading,
    day = null,
    week = null,
    pose,
    gauge,
    figure,
    unit,
    facts = [],
    longFacts = false,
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
            {heading}
            {gauge ?? (
                <RingGauge
                    tone={tone}
                    day={day}
                    week={week}
                    pose={pose}
                    className="mx-auto"
                />
            )}
            {figure !== undefined && (
                <div className="mt-5 flex flex-wrap items-end justify-between gap-x-3 gap-y-2">
                    <p className="type-hero flex-none whitespace-nowrap">
                        {figure}
                        {unit && (
                            <span className="type-title ml-1"> {unit}</span>
                        )}
                    </p>
                    {facts.length > 0 && (
                        <ul
                            className={cn(
                                'type-body min-w-0 flex-1 font-bold break-words',
                                longFacts
                                    ? 'basis-44 sm:text-right'
                                    : 'basis-18 text-right',
                            )}
                        >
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

import { Check } from 'lucide-react';
import { useEffect, useState } from 'react';

import type { Effort } from '@/types/inertia';

import { EASY_MATCH, EASY_PAIR } from '@/components/landing/demoRuns';
import PastYouCard from '@/components/run/PastYouCard';
import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { cn } from '@/lib/cn';
import { EFFORT_BAR_CLASS } from '@/lib/effort';

const RUNS = 50;
const STEP_MS = 750;

interface Rule {
    label: string;
    detail: string;
    /** The runs still standing once this rule is applied, by their place in the grid. */
    left: readonly number[];
}

const EASY_RUNS = [
    1, 3, 4, 6, 8, 9, 11, 13, 14, 16, 18, 21, 22, 24, 27, 28, 30, 33, 35, 37,
    40, 42, 45, 48,
];

const RULES: readonly Rule[] = [
    {
        label: 'same kind of run',
        detail: 'both easy, in the same pace band',
        left: EASY_RUNS,
    },
    {
        label: 'same distance',
        detail: 'within 500 m',
        left: [3, 8, 9, 16, 21, 24, 30, 35, 42, 48],
    },
    {
        label: 'same sort of day',
        detail: 'similar climb, and within 3 degrees',
        left: [3, 9, 16, 24, 30, 42],
    },
    {
        label: 'enough time between',
        detail: 'three weeks to a year apart',
        left: [9, 16, 30],
    },
    {
        label: 'the oldest one left',
        detail: 'so change has had time to show',
        left: [16],
    },
];

type DemoEffort = Extract<Effort, 'easy' | 'steady' | 'hard'>;

const effortOf = (index: number): DemoEffort => {
    if (EASY_RUNS.includes(index)) {
        return 'easy';
    }

    return index % 3 === 0 ? 'hard' : 'steady';
};

const DOT_SHAPE: Record<DemoEffort, string> = {
    easy: 'rounded-full',
    steady: 'rounded-[30%]',
    hard: 'rounded-[20%] rotate-45 scale-80',
};

const EFFORTS: readonly DemoEffort[] = ['easy', 'steady', 'hard'];

const ANSWER = `one match. ${EASY_MATCH.pace.seconds_per_km} sec/km faster than the same ${EASY_PAIR.past.km} km, ${EASY_PAIR.daysAgo} days ago.`;

/** Fifty past runs narrowed to the one the opening is compared with, a rule at a time. */
export default function MatchFinder() {
    const [applied, setApplied] = useState(0);
    const [searching, setSearching] = useState(false);
    const found = applied === RULES.length;
    const left = RULES[applied - 1]?.left;

    useEffect(() => {
        if (!searching || found) {
            return;
        }
        const timer = setTimeout(() => setApplied(applied + 1), STEP_MS);

        return () => clearTimeout(timer);
    }, [searching, applied, found]);

    const press = () => {
        if (found) {
            setApplied(0);
            setSearching(false);

            return;
        }
        if (searching) {
            return;
        }
        const still = window.matchMedia(
            '(prefers-reduced-motion: reduce)',
        ).matches;
        setApplied(still ? RULES.length : 1);
        setSearching(true);
    };

    return (
        <section>
            <h2 className="type-title">
                how we match today&apos;s {EASY_PAIR.now.km.toFixed(1)} km easy
                run
            </h2>
            <p className="type-body mt-1 text-text-2">
                the one from “a better day”, checked against {RUNS} past runs.
            </p>
            <Card className="mt-4 grid gap-5 min-[900px]:grid-cols-2 min-[900px]:items-center min-[900px]:gap-10 min-[900px]:p-6">
                <div aria-hidden="true">
                    <p className="type-figure">
                        {left?.length ?? RUNS}
                        <span className="type-body ml-1.5 tracking-normal">
                            {found ? 'match' : 'past runs'}
                        </span>
                    </p>
                    <div className="mt-4 grid grid-cols-10 justify-items-center gap-x-1.5 gap-y-2">
                        {Array.from({ length: RUNS }, (_, index) => {
                            const out = left && !left.includes(index);
                            const effort = effortOf(index);

                            return (
                                <span
                                    key={index}
                                    data-run={out ? 'out' : 'in'}
                                    className={cn(
                                        'size-5.5 transition-all duration-300 motion-reduce:transition-none',
                                        DOT_SHAPE[effort],
                                        out
                                            ? 'scale-30 bg-text-3 opacity-40'
                                            : EFFORT_BAR_CLASS[effort],
                                        found &&
                                            !out &&
                                            'scale-110 ring-2 ring-foreground ring-offset-4 ring-offset-card',
                                    )}
                                />
                            );
                        })}
                    </div>
                    <ul className="type-label mt-4 flex gap-4 text-text-2">
                        {EFFORTS.map((effort) => (
                            <li
                                key={effort}
                                className="flex items-center gap-1.5"
                            >
                                <span
                                    className={cn(
                                        'size-3',
                                        DOT_SHAPE[effort],
                                        EFFORT_BAR_CLASS[effort],
                                    )}
                                />
                                {effort}
                            </li>
                        ))}
                    </ul>
                </div>
                <div>
                    <ol className="divide-y divide-border">
                        {RULES.map((rule, index) => {
                            const ticked = index < applied;

                            return (
                                <li
                                    key={rule.label}
                                    className="flex min-h-13 items-center gap-3 py-1.5"
                                >
                                    <span
                                        aria-hidden
                                        className={cn(
                                            'flex size-6 flex-none items-center justify-center rounded-full border-[1.5px]',
                                            ticked
                                                ? 'border-foreground bg-foreground text-background'
                                                : 'border-border-strong',
                                        )}
                                    >
                                        {ticked && (
                                            <Icon
                                                icon={Check}
                                                width={14}
                                                height={14}
                                            />
                                        )}
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="type-body block font-bold">
                                            {rule.label}
                                        </span>
                                        <span className="type-label block text-text-2">
                                            {rule.detail}
                                        </span>
                                    </span>
                                    {ticked && (
                                        <span className="type-label flex-none text-text-2">
                                            {rule.left.length} left
                                        </span>
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                    <PillButton
                        tone="ghost"
                        onClick={press}
                        aria-disabled={searching && !found}
                        className="mt-3 w-full justify-center"
                    >
                        {found ? 'start again' : 'find the match'}
                    </PillButton>
                </div>
            </Card>
            <p role="status" className="sr-only">
                {found && ANSWER}
            </p>
            {found && (
                <div className="reveal mt-4">
                    <PastYouCard match={EASY_MATCH} sample />
                </div>
            )}
        </section>
    );
}

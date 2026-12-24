import { useState } from 'react';

import type { MascotPose } from '@/components/temari/TemariMascot';
import type { HeroTone } from '@/lib/effort';

import HeaderBrandMark from '@/components/HeaderBrandMark';
import { EASY_PAIR, TEMPO_PAIR } from '@/components/landing/demoRuns';
import EffortHero from '@/components/temari/EffortHero';
import RingGauge, { RING_STROKES } from '@/components/temari/RingGauge';
import { cn } from '@/lib/cn';
import { formatMonthDayId, formatPace, parseNaiveLocalDate } from '@/lib/pace';

type Pair = typeof EASY_PAIR | typeof TEMPO_PAIR;

interface Outcome {
    label: string;
    tone: HeroTone;
    pose: MascotPose;
    pair: Pair | null;
    figure: string;
    unit: string;
    facts: readonly string[];
    voice: string;
}

const gapOf = ({ now, past }: Pair): string =>
    `${Math.abs(past.paceSec - now.paceSec)}`;

const OUTCOMES: readonly Outcome[] = [
    {
        label: 'a better day',
        tone: 'easy',
        pose: 'blazing',
        pair: EASY_PAIR,
        figure: gapOf(EASY_PAIR),
        unit: 'sec/km faster',
        facts: [
            `${EASY_PAIR.now.km.toFixed(1)} km easy`,
            `${EASY_PAIR.daysAgo} days on`,
            `${EASY_PAIR.past.hr - EASY_PAIR.now.hr} bpm lower`,
        ],
        voice: "i found its twin from august. you're quicker now.",
    },
    {
        label: 'a worse one',
        tone: 'steady',
        pose: 'concerned',
        pair: TEMPO_PAIR,
        figure: gapOf(TEMPO_PAIR),
        unit: 'sec/km slower',
        facts: [
            `${TEMPO_PAIR.now.km.toFixed(1)} km tempo`,
            `${TEMPO_PAIR.daysAgo} days on`,
            `${TEMPO_PAIR.now.hr - TEMPO_PAIR.past.hr} bpm higher`,
        ],
        voice: "slower than october, and it cost more. i won't dress it up.",
    },
    {
        label: 'too early',
        tone: 'rest',
        pose: 'thinking',
        pair: null,
        figure: '1',
        unit: 'match so far',
        facts: ['3 needed', 'to call', 'a trend'],
        voice: 'one match so far. not a trend yet.',
    },
];

const QUICKER_SHARE = 0.88;

/** The quicker run's arc is the longer one, by as much as the gap. */
const ringShare = ({ now, past }: Pair, run: 'now' | 'past'): number =>
    QUICKER_SHARE -
    ({ now, past }[run].paceSec - Math.min(now.paceSec, past.paceSec)) / 100;

const dayName = (date: string): string =>
    formatMonthDayId(parseNaiveLocalDate(date)!);

/** The page's opening: one run against its match, and what the app says when it goes well, badly or cannot be called. */
export default function PairHero() {
    const [outcome, setOutcome] = useState<Outcome>(OUTCOMES[0]!);
    const { tone, pose, pair } = outcome;
    const lightBlock = tone === 'steady';

    return (
        <div className="mx-auto w-full min-[900px]:max-w-column min-[900px]:px-6 min-[1280px]:max-w-column-wide max-[899px]:not-in-[main:first-child]:pt-2 max-[899px]:in-[main:first-child]:-mt-[max(1rem,env(safe-area-inset-top))]">
            <EffortHero
                tone={tone}
                className={cn(
                    'transition-colors duration-300 motion-reduce:transition-none',
                    'max-[899px]:in-[main:first-child]:rounded-t-none max-[899px]:in-[main:first-child]:pt-[max(1rem,env(safe-area-inset-top))]',
                    'min-[900px]:grid min-[900px]:grid-cols-2 min-[900px]:gap-x-10 min-[900px]:px-7 min-[900px]:pt-5 min-[900px]:*:col-start-2 min-[900px]:*:last:col-start-1 min-[900px]:*:last:row-start-3 min-[900px]:*:last:self-end',
                )}
                heading={
                    <header className="mb-2 min-[900px]:col-start-1! min-[900px]:row-span-2 min-[900px]:mb-0">
                        <HeaderBrandMark
                            className={cn(
                                'min-h-9 [--bar-mark:var(--color-horizon)]',
                                lightBlock && '[--bar-mark:currentColor]',
                            )}
                        />
                        <h1 className="mt-1 font-serif text-display-sm font-semibold text-balance italic min-[900px]:mt-6 min-[900px]:text-display-md">
                            you vs past you.
                        </h1>
                        <p className="type-body mt-1.5 max-w-[36ch] min-[900px]:mt-3">
                            we find a run like today&apos;s in your own past,
                            and tell you what changed.
                        </p>
                    </header>
                }
                gauge={
                    <div>
                        <RingGauge
                            tone={tone}
                            day={pair && ringShare(pair, 'now')}
                            week={pair && ringShare(pair, 'past')}
                            pose={pose}
                            className="mx-auto size-32 min-[900px]:size-44"
                        />
                        <ul className="type-label mt-2 flex justify-center gap-5">
                            {pair === null ? (
                                <li>nothing to fill yet</li>
                            ) : (
                                <>
                                    <RingKey stroke={RING_STROKES[tone].day}>
                                        today {formatPace(pair.now.paceSec)}/km
                                    </RingKey>
                                    <RingKey stroke={RING_STROKES[tone].week}>
                                        {dayName(pair.past.date)}{' '}
                                        {formatPace(pair.past.paceSec)}/km
                                    </RingKey>
                                </>
                            )}
                        </ul>
                    </div>
                }
                figure={outcome.figure}
                unit={
                    <span className="inline-block w-min leading-none whitespace-normal">
                        {outcome.unit}
                    </span>
                }
                facts={outcome.facts}
                voice={
                    <span className="block min-h-[2.48em] max-[359px]:min-h-[3.72em]">
                        {outcome.voice}
                    </span>
                }
                action={
                    <div
                        role="group"
                        aria-label="how a comparison can go"
                        className="flex gap-1.5"
                    >
                        {OUTCOMES.map((option) => (
                            <button
                                key={option.label}
                                type="button"
                                aria-pressed={option === outcome}
                                onClick={() => setOutcome(option)}
                                className={cn(
                                    'type-label pressable focus-ring-on-sky min-h-11 min-w-0 flex-1 rounded-full px-1.5 text-center',
                                    lightBlock
                                        ? 'bg-sky/12 text-sky aria-pressed:bg-sky aria-pressed:text-cream'
                                        : 'bg-sky/25 text-cream aria-pressed:bg-cream aria-pressed:text-sky',
                                )}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>
                }
            />
        </div>
    );
}

function RingKey({
    stroke,
    children,
}: Readonly<{ stroke: string; children: React.ReactNode }>) {
    return (
        <li className="flex items-center gap-1.5">
            <svg viewBox="0 0 10 10" className="size-2.5" aria-hidden>
                <path
                    d="M5 5h0.01"
                    strokeWidth={10}
                    strokeLinecap="round"
                    className={stroke}
                />
            </svg>
            <span>{children}</span>
        </li>
    );
}

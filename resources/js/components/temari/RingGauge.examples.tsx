import type { HeroTone } from '@/lib/effort';

import RingGauge from '@/components/temari/RingGauge';
import { type CatalogueEntry } from '@/lib/catalogue';
import { cn } from '@/lib/cn';
import { EFFORT_BLOCK_CLASS } from '@/lib/effort';

const TONES: readonly HeroTone[] = ['easy', 'steady', 'hard', 'rest', 'race'];

const FILLS: ReadonlyArray<{
    label: string;
    day: number | null;
    week: number | null;
}> = [
    { label: 'nothing to fill', day: null, week: null },
    { label: 'not started', day: 0, week: 0.3 },
    { label: 'partway', day: 0.6, week: 0.5 },
    { label: 'done and over', day: 1.2, week: 1 },
];

export default {
    name: 'RingGauge',
    description:
        "Temari's two arcs as a gauge: today's distance on the outer ring, the week's on the inner one. Lives inside EffortHero; decorative, so the numbers are always printed beside it.",
    usage: `<RingGauge tone="easy" day={0.84} week={0.38} pose="blazing" />`,
    states: [
        {
            name: 'every tone',
            render: () => (
                <div className="flex flex-wrap gap-3">
                    {TONES.map((tone) => (
                        <div
                            key={tone}
                            className={cn(
                                'rounded-md p-3',
                                EFFORT_BLOCK_CLASS[tone],
                            )}
                        >
                            <RingGauge
                                tone={tone}
                                day={0.84}
                                week={0.38}
                                className="size-28"
                            />
                        </div>
                    ))}
                </div>
            ),
        },
        {
            name: 'fills',
            render: () => (
                <div className="flex flex-wrap gap-3">
                    {FILLS.map(({ label, day, week }) => (
                        <figure
                            key={label}
                            className={cn(
                                'rounded-md p-3',
                                EFFORT_BLOCK_CLASS.easy,
                            )}
                        >
                            <RingGauge
                                tone="easy"
                                day={day}
                                week={week}
                                className="size-28"
                            />
                            <figcaption className="type-label mt-2 text-center">
                                {label}
                            </figcaption>
                        </figure>
                    ))}
                </div>
            ),
        },
    ],
} satisfies CatalogueEntry;

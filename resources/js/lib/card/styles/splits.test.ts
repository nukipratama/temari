import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { printFacts } from '@/lib/card/facts';
import { EMBER_DEEP, HORIZON, LEAF_DEEP, SKY } from '@/lib/card/palette';
import { layoutColumns, renderSplits } from '@/lib/card/styles/splits';
import { resetMeasureContext } from '@/lib/card/svg';
import { ALL_FACTS, CARD_WIDTH, type CardFactsPayload } from '@/lib/card/types';
import { stubBrowserTextMetrics } from '@/test/cardMetrics';
import { SPLIT_RUNS, splitFacts } from '@/test/splitRuns';

const RUNS = Object.keys(SPLIT_RUNS) as Array<keyof typeof SPLIT_RUNS>;
const INTERVALS = { type: 'intervals' as const, blocks: null };
const RACE = { form: 'race' as const, kind: 'race day' };

function render(
    run: keyof typeof SPLIT_RUNS,
    overrides: Partial<CardFactsPayload> = {},
): string {
    return renderSplits(
        printFacts(
            splitFacts(run, {
                workout: SPLIT_RUNS[run].mode === 'reps' ? INTERVALS : null,
                ...overrides,
            }),
            ALL_FACTS,
        ),
    ).svg;
}

function texts(svg: string) {
    return [...svg.matchAll(/<text([^>]*)>([^<]*)<\/text>/g)].map((match) => ({
        value: match[2] ?? '',
        fill: /fill="(#[0-9a-f]{6})"/.exec(match[1] ?? '')?.[1] ?? '',
        y: Number(/ y="([^"]+)"/.exec(match[1] ?? '')?.[1]),
        rotated: (match[1] ?? '').includes('rotate(-90'),
    }));
}

const values = (svg: string) => texts(svg).map((each) => each.value);

const paces = (svg: string) =>
    values(svg).filter((value) => /^\d:\d\d$/.test(value));

function rects(svg: string) {
    const body = svg.replace(/<defs>.*<\/defs>/, '');

    return [...body.matchAll(/<rect([^>]*)\/>/g)].map((match) => ({
        fill: /fill="([^"]+)"/.exec(match[1] ?? '')?.[1] ?? '',
        opacity: /fill-opacity="([^"]+)"/.exec(match[1] ?? '')?.[1] ?? null,
        height: Number(/height="([^"]+)"/.exec(match[1] ?? '')?.[1] ?? 0),
    }));
}

beforeEach(() => stubBrowserTextMetrics());

afterEach(() => {
    vi.restoreAllMocks();
    resetMeasureContext();
});

describe('splits card', () => {
    it("draws every picked run full bleed on the run's colour, with no empty caption", () => {
        for (const run of RUNS) {
            const svg = render(run, { effort: 'hard' });
            const height = Number(/ height="(\d+)"/.exec(svg)?.[1]);

            expect(svg, run).toContain(
                `width="${CARD_WIDTH}" height="${height}" viewBox="0 0 ${CARD_WIDTH} ${height}"`,
            );
            expect(rects(svg)[0], run).toMatchObject({
                fill: EMBER_DEEP,
                height,
            });
            expect(svg, run).not.toContain('></text>');
            expect(svg, run).toContain('>temari<');
        }
        expect(rects(render('easy'))[0]?.fill).toBe(LEAF_DEEP);
    });

    it('sets each km pace on its bar, the fastest bar in lime and the partial km turned up', () => {
        const svg = render('easy');

        expect(paces(svg)).toEqual([
            '6:02',
            '6:05',
            '6:07',
            '6:11',
            '6:14',
            '6:18',
            '6:20',
        ]);
        expect(
            texts(svg)
                .filter((each) => each.rotated)
                .map((each) => each.value),
        ).toEqual(['6:20']);
        expect(rects(svg).filter((bar) => bar.fill === HORIZON)).toHaveLength(
            1,
        );
        expect(values(svg)).toEqual(
            expect.arrayContaining(['1', '2', '3', '4', '5', '6']),
        );
    });

    it('charts every km of a long run but hangs whole-km chunk paces on brackets under the axis', () => {
        const svg = render('long');

        expect(rects(svg).slice(1)).toHaveLength(22 + 7);
        expect(rects(svg).filter((bar) => bar.fill === HORIZON)).toHaveLength(
            2,
        );
        expect(paces(svg)).toEqual([
            '5:44',
            '5:40',
            '5:36',
            '5:31',
            '5:27',
            '5:22',
            '5:14',
            '4:58',
        ]);
        expect(values(svg)).not.toContain('10');
    });

    it('heads a session with its reps, numbers them, and draws recoveries thin and unnumbered', () => {
        const svg = render('eight');
        const bars = rects(svg).slice(1);
        const recoveries = bars.filter((bar) => bar.opacity === '0.2');
        const reps = bars.filter((bar) => bar.opacity === '0.32');

        expect(values(svg)).toEqual(
            expect.arrayContaining([
                '6 × 800 m',
                'warm',
                '1',
                '6',
                'cool',
                '5:55',
                '4:01',
                '6:05',
            ]),
        );
        expect(recoveries).toHaveLength(5);
        expect(reps).toHaveLength(5);
        expect(Math.max(...recoveries.map((bar) => bar.height))).toBeLessThan(
            Math.min(...reps.map((bar) => bar.height)) / 5,
        );
        expect(bars.filter((bar) => bar.opacity === '0.12')).toHaveLength(2);
    });

    it('stands each rep on its own length or time when they differ', () => {
        expect(values(render('pyramid'))).toEqual(
            expect.arrayContaining(['intervals', '400 m', '800 m', '1.2 km']),
        );
        expect(values(render('timePyramid'))).toEqual(
            expect.arrayContaining(['intervals', '60 s', '2 min', '3 min']),
        );
        expect(values(render('timed'))).toContain('4 × 4 min');
    });

    it('lists more than ten reps in two columns under the chart instead of on the bars', () => {
        const svg = render('four');
        const height = (each: string) =>
            Number(/ height="(\d+)"/.exec(each)?.[1]);

        expect(values(svg)).toEqual(
            expect.arrayContaining([
                'warm-up',
                '1 · 400 m',
                '12 · 400 m',
                'cool-down',
            ]),
        );
        expect(
            texts(svg).find((each) => each.value === '12 · 400 m')?.fill,
        ).toBe(SKY);
        expect(rects(svg).filter((bar) => bar.fill === HORIZON)).toHaveLength(
            2,
        );
        expect(height(svg)).toBeGreaterThan(height(render('eight')));
    });

    it('leads a record with its time and heads it by what the run was', () => {
        const svg = render('eight', {
            form: 'pr',
            new_best: true,
            km: '9.6',
            time: '39:29',
        });

        expect(values(svg)).toEqual(
            expect.arrayContaining(['new best', '6 × 800 m', '39:29']),
        );
        expect(values(svg)).toContain('9.6 km');
    });

    it('lays the average pace of a race across its km bars, clear of their paces', () => {
        const svg = render('easy', { ...RACE, race_name: 'City 10K' });
        const average = Number(
            /<line x1="68" y1="([^"]+)"[^>]*stroke-dasharray="14 12"/.exec(
                svg,
            )?.[1],
        );

        expect(values(svg)).toEqual(
            expect.arrayContaining(['City 10K', 'race day']),
        );
        expect(average).toBeGreaterThan(0);
        for (const { value, y, rotated } of texts(svg)) {
            if (!/^\d:\d\d$/.test(value) || rotated) continue;
            expect(average < y - 28 || average > y, value).toBe(true);
        }
        expect(render('easy')).not.toContain('stroke-dasharray');
        expect(render('eight', RACE)).not.toContain('stroke-dasharray');
    });

    it('heads a race that also set a record as both', () => {
        const svg = render('easy', {
            ...RACE,
            race_name: 'City 10K',
            new_best: true,
        });

        expect(values(svg)).toEqual(
            expect.arrayContaining(['City 10K', 'race day', 'new best']),
        );
    });

    it('prints no caption, even when the run has one', () => {
        expect(render('eight', { flavor: 'Six clean 800s.' })).not.toMatch(
            /Six|clean/,
        );
    });

    it('draws only the frame and the run facts when there are no splits', () => {
        const svg = render('easy', {
            splits: null,
            splits_unavailable: 'under 3 km',
        });

        expect(rects(svg)).toHaveLength(1);
        expect(svg).toContain('>temari<');
    });

    it('lays columns of one width, a recovery thin between them', () => {
        const bar = { metres: 1000, seconds: 300, fastest: false };
        const columns = layoutColumns(
            [
                { ...bar, kind: 'rep', strength: 1 },
                { ...bar, kind: 'recovery', strength: 0.07 },
                { ...bar, kind: 'rep', strength: 0.5 },
            ],
            0,
            500,
            1000,
            400,
        );

        expect(columns.map((column) => column.w)).toEqual([479, 16, 479]);
        expect(columns.map((column) => column.top)).toEqual([100, 472, 300]);
    });
});

import { describe, expect, it } from 'vitest';

import { printFacts } from '@/lib/card/facts';
import { HORIZON, INK_ON_SKY, SKY_DEEP } from '@/lib/card/palette';
import { layoutColumns, renderSplits } from '@/lib/card/styles/splits';
import { ALL_FACTS, CARD_WIDTH, type CardFactsPayload } from '@/lib/card/types';
import { SPLIT_RUNS, splitFacts } from '@/test/splitRuns';

const RUNS = Object.keys(SPLIT_RUNS) as Array<keyof typeof SPLIT_RUNS>;
const INTERVALS = { type: 'intervals' as const, blocks: null };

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

function texts(
    svg: string,
): Array<{ value: string; fill: string; rotated: boolean }> {
    return [...svg.matchAll(/<text([^>]*)>([^<]*)<\/text>/g)].map((match) => ({
        value: match[2] ?? '',
        fill: /fill="(#[0-9a-f]{6})"/.exec(match[1] ?? '')?.[1] ?? '',
        rotated: (match[1] ?? '').includes('rotate(-90'),
    }));
}

function rects(
    svg: string,
): Array<{ fill: string; opacity: string | null; height: number }> {
    return [...svg.matchAll(/<rect([^>]*)\/>/g)].map((match) => ({
        fill: /fill="([^"]+)"/.exec(match[1] ?? '')?.[1] ?? '',
        opacity:
            /fill-opacity="([^"]+)"|opacity="([^"]+)"/
                .exec(match[1] ?? '')
                ?.slice(1)
                .find(Boolean) ?? null,
        height: Number(/height="([^"]+)"/.exec(match[1] ?? '')?.[1] ?? 0),
    }));
}

describe('splits card', () => {
    it('draws every picked run full bleed on the sky ground, as tall as its chart and list, with no empty caption', () => {
        for (const run of RUNS) {
            const svg = render(run);
            const height = Number(/ height="(\d+)"/.exec(svg)?.[1]);

            expect(svg, run).toContain(
                `width="${CARD_WIDTH}" height="${height}" viewBox="0 0 ${CARD_WIDTH} ${height}"`,
            );
            expect(rects(svg)[0], run).toMatchObject({
                fill: SKY_DEEP,
                height,
            });
            expect(svg, run).not.toContain('></text>');
            expect(svg, run).toContain('>temari<');
        }
        const height = (svg: string) =>
            Number(/ height="(\d+)"/.exec(svg)?.[1]);
        expect(height(render('four'))).toBeGreaterThan(height(render('eight')));
    });

    it('sets each km pace on its bar, the fastest in lime and the partial km turned up beside its short bar', () => {
        const labels = texts(render('easy'));
        const paces = labels.filter((label) => /^\d:\d\d$/.test(label.value));

        expect(paces.map((label) => label.value)).toEqual([
            '6:02',
            '6:05',
            '6:07',
            '6:11',
            '6:14',
            '6:18',
            '6:20',
        ]);
        expect(paces[0]?.fill).toBe(HORIZON);
        expect(paces.slice(1).every((label) => label.fill !== HORIZON)).toBe(
            true,
        );
        expect(paces.at(-1)?.rotated).toBe(true);
        expect(paces[0]?.rotated).toBe(false);
        expect(labels.map((label) => label.value)).toEqual(
            expect.arrayContaining(['1', '2', '3', '4', '5', '6']),
        );
    });

    it('charts every km of a long run but hangs whole-km chunk paces on brackets under the axis', () => {
        const svg = render('long');
        const labels = texts(svg);
        const bars = rects(svg).slice(1);

        expect(bars).toHaveLength(22);
        expect(bars.filter((bar) => bar.fill === HORIZON)).toHaveLength(1);
        expect(
            labels
                .filter((label) => /^\d:\d\d$/.test(label.value))
                .map((label) => label.value),
        ).toEqual([
            '5:44',
            '5:40',
            '5:36',
            '5:31',
            '5:27',
            '5:22',
            '5:14',
            '4:58',
        ]);
        expect(labels.find((label) => label.value === '5:14')?.fill).toBe(
            HORIZON,
        );
        expect(labels.some((label) => label.value === '10')).toBe(false);
        expect(svg.match(/<line /g)?.length).toBe(1 + 7 * 3);
    });

    it('heads a session with its reps and sets each rep as length and pace, recoveries thin and unnumbered', () => {
        const svg = render('eight');
        const labels = texts(svg);
        const bars = rects(svg).slice(1);

        expect(labels[0]?.value).toBe('INTERVALS · 6 × 800 m');
        expect(labels.map((label) => label.value)).toEqual(
            expect.arrayContaining([
                '2.0 km · 5:55/km',
                '800 m · 4:07/km',
                '800 m · 4:01/km',
                '1.5 km · 6:05/km',
                'WU',
                'CD',
            ]),
        );
        expect(
            labels.find((label) => label.value === '800 m · 4:01/km')?.fill,
        ).toBe(HORIZON);
        expect(
            labels.find((label) => label.value === '2.0 km · 5:55/km')?.fill,
        ).toBe(INK_ON_SKY);

        const recoveries = bars.filter((bar) => bar.fill === INK_ON_SKY);
        const reps = bars.filter(
            (bar) => bar.fill !== INK_ON_SKY && bar.opacity === null,
        );
        expect(recoveries).toHaveLength(5);
        expect(Math.max(...recoveries.map((bar) => bar.height))).toBeLessThan(
            Math.min(...reps.map((bar) => bar.height)) / 5,
        );
        expect(bars.filter((bar) => bar.opacity === '0.32')).toHaveLength(2);
    });

    it('lists more than ten reps in two columns under the chart instead of on the bars', () => {
        const labels = texts(render('four'));
        const svg = render('four');

        expect(labels.filter((label) => label.value === 'REP')).toHaveLength(2);
        expect(labels.filter((label) => label.value === '400 m')).toHaveLength(
            12,
        );
        expect(labels.some((label) => / m · \d/.test(label.value))).toBe(false);
        expect(labels.find((label) => label.value === '3:42/km')?.fill).toBe(
            SKY_DEEP,
        );
        expect(rects(svg).filter((rect) => rect.fill === HORIZON)).toHaveLength(
            2,
        );
    });

    it('prints no caption, even when the run has one', () => {
        const svg = render('eight', { flavor: 'Six clean 800s.' });

        expect(svg).not.toContain('Fraunces" font-size="42');
        expect(svg).not.toMatch(/>Six clean/);
    });

    it('keeps the time in the stat row on a race, never a second distance under the distance hero', () => {
        const labels = texts(
            render('long', { form: 'race', kind: 'RACE' }),
        ).map((label) => label.value);

        expect(labels).toContain('TIME');
        expect(labels).not.toContain('DISTANCE');
    });

    it('makes a PR finish time the hero, tagged new best by the heading, the distance in the stat row', () => {
        const svg = render('easy', {
            form: 'pr',
            kind: 'PERSONAL RECORD',
            time: '39:29',
        });
        const labels = texts(svg);

        expect(labels[0]?.value).toBe('PERSONAL RECORD');
        expect(labels[1]).toMatchObject({ value: 'NEW BEST', fill: SKY_DEEP });
        expect(
            rects(svg).some(
                (rect) => rect.fill === HORIZON && rect.height < 50,
            ),
        ).toBe(true);
        expect(svg).toMatch(/font-family="Fraunces"[^>]*>39:29</);
        expect(labels.map((label) => label.value)).toEqual(
            expect.arrayContaining(['DISTANCE', '6.40 km']),
        );
        expect(labels.some((label) => label.value === 'KM')).toBe(false);
        expect(labels.some((label) => label.value === 'TIME')).toBe(false);
    });

    it('heads a race with its name and lays its average pace across the bars as a dashed line', () => {
        const svg = render('long', {
            form: 'race',
            kind: 'RACE',
            race_name: 'JAKARTA HALF MARATHON',
            pace: '5:30',
        });
        const labels = texts(svg);

        expect(labels[0]?.value).toBe('JAKARTA HALF MARATHON');
        expect(labels.map((label) => label.value)).toEqual(
            expect.arrayContaining(['TIME', 'KM', 'AVG 5:30']),
        );
        expect(svg).toMatch(
            /<line [^>]*stroke="#ade047"[^>]*stroke-dasharray="10 8"/,
        );
        expect(render('long')).not.toContain('stroke-dasharray');
    });

    it('heads a timed session by its minutes and a mixed-time one by its kind alone', () => {
        expect(texts(render('timed'))[0]?.value).toBe('INTERVALS · 4 × 4 min');
        expect(texts(render('timePyramid'))[0]?.value).toBe('INTERVALS');
        expect(texts(render('timed')).map((label) => label.value)).toContain(
            '4 min · 3:52/km',
        );
    });

    it('heads a race by its name even when its laps show reps', () => {
        expect(
            texts(
                render('eight', {
                    form: 'race',
                    race_name: 'TRACK MEET',
                }),
            )[0]?.value,
        ).toBe('TRACK MEET');
    });

    it('heads a run that was no workout by its kind, whatever its splits', () => {
        expect(texts(render('eight', { workout: null }))[0]?.value).toBe(
            'EASY RUN',
        );
    });

    it('draws only the frame and the run facts when there are no splits', () => {
        const svg = renderSplits(
            printFacts(
                splitFacts('easy', {
                    splits: null,
                    splits_unavailable: 'under 3 km',
                }),
                ALL_FACTS,
            ),
        ).svg;

        expect(rects(svg)).toHaveLength(1);
        expect(svg).toContain('>temari<');
    });

    it('lays columns as wide as their distance, with a floor for a short recovery', () => {
        const columns = layoutColumns(
            [
                {
                    kind: 'km',
                    metres: 1000,
                    seconds: 300,
                    strength: 1,
                    fastest: true,
                },
                {
                    kind: 'recovery',
                    metres: 1,
                    seconds: 60,
                    strength: 0.07,
                    fastest: false,
                },
                {
                    kind: 'km',
                    metres: 1000,
                    seconds: 300,
                    strength: 0.5,
                    fastest: false,
                },
            ],
            0,
            500,
            1000,
            400,
            10,
        );

        expect(columns.map((column) => Math.round(column.w))).toEqual([
            487, 6, 487,
        ]);
        expect(columns.map((column) => column.top)).toEqual([100, 472, 300]);
    });
});

import { describe, expect, it } from 'vitest';

import { printFacts } from '@/lib/card/facts';
import { HORIZON, INK, WHITE } from '@/lib/card/palette';
import { renderSticker, STICKER_BOX } from '@/lib/card/styles/stickers';
import {
    ALL_FACTS,
    STICKER_INKS,
    STICKER_STYLES,
    type RunForm,
} from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';
import { splitFacts } from '@/test/splitRuns';

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];

const LINE =
    'Held 5:37 for all ten kilometres and still had a kick left. That is not tired legs talking, so next week the long run gets longer, and longer.';

const facts = (form: RunForm = 'easy', flavor: string | null = LINE) =>
    printFacts(
        makeCardFacts({
            form,
            flavor,
            polyline: form === 'nogps' ? null : makeCardFacts().polyline,
        }),
        ALL_FACTS,
    );

const voiceRows = (svg: string) =>
    [
        ...svg.matchAll(
            /<text[^>]*font-family="Fraunces"[^>]*font-style="italic"[^>]*>([^<]*)</g,
        ),
    ].map((match) => match[1]);

const fills = (svg: string) =>
    new Set(
        [...svg.matchAll(/(?:fill|stroke)="(#[0-9a-f]{6})"/g)].map(
            (match) => match[1],
        ),
    );

describe('stickers', () => {
    it('draws every sticker for every form and ink in its square box', () => {
        for (const style of STICKER_STYLES) {
            for (const ink of STICKER_INKS) {
                for (const form of FORMS) {
                    const svg = renderSticker(facts(form), style, ink);

                    expect(svg, `${style}/${ink}/${form}`).toContain(
                        `width="${STICKER_BOX}" height="${STICKER_BOX}"`,
                    );
                    expect(svg, `${style}/${ink}/${form}`).not.toContain(
                        '></text>',
                    );
                }
            }
        }
    });

    it('sets every glyph in the white ink, the mark keeping its horizon arc', () => {
        for (const style of STICKER_STYLES) {
            expect(
                fills(renderSticker(facts(), style, 'white')),
                style,
            ).toEqual(new Set([WHITE, HORIZON]));
        }
    });

    it('sets every glyph in the black ink, the mark keeping its horizon arc', () => {
        for (const style of STICKER_STYLES) {
            expect(
                fills(renderSticker(facts(), style, 'black')),
                style,
            ).toEqual(new Set([INK, HORIZON]));
        }
    });

    it('puts nothing behind the glyphs: no plate, border, filter or shadow', () => {
        for (const style of STICKER_STYLES) {
            for (const ink of STICKER_INKS) {
                const svg = renderSticker(facts(), style, ink);

                expect(svg, `${style}/${ink}`).not.toMatch(
                    /<rect|<filter|feDropShadow|<image|fill-opacity|stroke-opacity/,
                );
            }
        }
    });

    it('stacks distance, pace and time in the stats column, over the lockup', () => {
        const svg = renderSticker(facts(), 'stats', 'white');

        for (const value of [
            'DISTANCE',
            '5.28 km',
            'PACE',
            '6:07/km',
            'TIME',
            '32:18',
            'temari',
        ]) {
            expect(svg).toContain(`>${value}<`);
        }
    });

    it('sets one big distance over its caption on the big figure', () => {
        const svg = renderSticker(facts(), 'figure', 'white');

        expect(svg).toContain('>5.28<');
        expect(svg).toContain('>KM  ·  EASY RUN  ·  32:18<');
    });

    it('draws the route on the route stickers, and none without one', () => {
        for (const style of ['route', 'trace'] as const) {
            expect(renderSticker(facts(), style, 'white'), style).toMatch(
                /<path d="M[^"]+L/,
            );
            expect(
                renderSticker(facts('nogps'), style, 'white'),
                style,
            ).not.toMatch(/<path d="M[^"]+L/);
        }
        expect(renderSticker(facts(), 'route', 'white')).toContain(
            '>DISTANCE<',
        );
    });

    it('draws the same sticker at a larger scale for the crop', () => {
        const svg = renderSticker(facts(), 'figure', 'black', 2);

        expect(svg).toContain(
            `width="${STICKER_BOX * 2}" height="${STICKER_BOX * 2}" viewBox="0 0 ${STICKER_BOX * 2} ${STICKER_BOX * 2}"`,
        );
        expect(svg).toContain('transform="scale(2)"');
    });

    it('sets the one-liner as a block beside the mark, in at most six rows', () => {
        for (const ink of STICKER_INKS) {
            const svg = renderSticker(facts(), 'line', ink);
            const rows = voiceRows(svg);

            expect(rows.length, ink).toBeGreaterThan(3);
            expect(rows.length, ink).toBeLessThanOrEqual(6);
            expect(rows.join(' ')).toBe(LINE);
            expect(svg, ink).not.toContain('font-size="64"');
            expect(svg).toContain(`stroke="${HORIZON}"`);
        }
    });

    it('keeps a short one-liner at the full voice size', () => {
        const svg = renderSticker(
            facts('easy', 'even splits.'),
            'line',
            'white',
        );

        expect(voiceRows(svg)).toEqual(['even splits.']);
        expect(svg).toContain('font-size="64"');
    });

    it('keeps a mid-length one-liner at the full voice size while it fits six rows', () => {
        const value =
            'even splits the whole way, and the last one was the fastest.';
        const svg = renderSticker(facts('easy', value), 'line', 'white');
        const rows = voiceRows(svg);

        expect(rows.length).toBeGreaterThan(3);
        expect(rows.length).toBeLessThanOrEqual(6);
        expect(rows.join(' ')).toBe(value);
        expect(svg).toContain('font-size="64"');
    });

    it('draws nothing for the one-liner when the run has no flavor line', () => {
        expect(
            renderSticker(facts('easy', null), 'line', 'white'),
        ).not.toContain('<text');
    });

    describe('splits', () => {
        const sticker = (
            run: Parameters<typeof splitFacts>[0],
            ink: (typeof STICKER_INKS)[number] = 'white',
        ) =>
            renderSticker(
                printFacts(splitFacts(run), ALL_FACTS),
                'splitbars',
                ink,
            );

        const paces = (svg: string) =>
            [
                ...svg.matchAll(
                    /<text[^>]*font-family="Fraunces" font-size="[^"]+" font-weight="600" font-style="italic"[^>]*>([^<]*)</g,
                ),
            ].map((match) => match[1]);

        const shapes = (svg: string) =>
            [...svg.matchAll(/<path d="(M[^"]+)"/g)].map(
                (match) => match[1] ?? '',
            );

        it('ends each bar in its pace in the Fraunces figure, a caret on the fastest', () => {
            const svg = sticker('easy');

            expect(paces(svg)).toEqual([
                '6:02',
                '6:05',
                '6:07',
                '6:11',
                '6:14',
                '6:18',
                '6:20',
            ]);
            expect(shapes(svg).filter((d) => d.includes('L'))).toHaveLength(1);
        });

        it('draws a long run as its whole-km chunks, the partial km apart', () => {
            const svg = sticker('long');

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
            for (const label of ['3', '6', '21', '21.1']) {
                expect(svg).toContain(`>${label}<`);
            }
        });

        it('ticks each recovery between the reps and outlines warm-up and cool-down', () => {
            const svg = sticker('eight');
            const ticks = shapes(svg).filter((d) => d.includes('h60v'));

            expect(paces(svg)).toEqual([
                '5:55',
                '4:07',
                '4:06',
                '4:05',
                '4:05',
                '4:04',
                '4:01',
                '6:05',
            ]);
            expect(ticks).toHaveLength(5);
            expect(svg.match(/stroke-width="6"/g)).toHaveLength(2);
        });

        it('wraps a session of more than ten reps into two columns side by side, inside its box', () => {
            const svg = sticker('four');
            const xs = [
                ...svg.matchAll(
                    /<text x="([^"]+)" y="([^"]+)" font-family="Fraunces"/g,
                ),
            ].map((match) => ({ x: Number(match[1]), y: Number(match[2]) }));
            const columns = new Set(
                xs.map(({ x }) => (x < STICKER_BOX / 2 ? 'left' : 'right')),
            );

            const labelX = (label: string) =>
                Number(
                    new RegExp(`<text x="([^"]+)"[^>]*>${label}</text>`).exec(
                        svg,
                    )?.[1],
                );

            expect(paces(svg)).toHaveLength(14);
            expect(columns).toEqual(new Set(['left', 'right']));
            expect(labelX('1')).toBeLessThan(STICKER_BOX / 2);
            expect(labelX('7')).toBeGreaterThan(STICKER_BOX / 2);
            expect(labelX('7')).toBe(labelX('CD'));
            expect(Math.max(...xs.map(({ y }) => y))).toBeLessThan(
                STICKER_BOX - 100,
            );
            expect(paces(sticker('eight')).length).toBe(8);
        });

        const monoTexts = (svg: string) =>
            [
                ...svg.matchAll(
                    /<text[^>]*font-family="JetBrains Mono"[^>]*>([^<]*)</g,
                ),
            ].map((match) => match[1]);

        const perKm = (svg: string) =>
            monoTexts(svg).filter((each) => each === '/km');

        const summaryOf = (
            run: Parameters<typeof splitFacts>[0],
            km: string,
            time: string,
        ) =>
            monoTexts(
                renderSticker(
                    printFacts(splitFacts(run, { km, time }), ALL_FACTS),
                    'splitbars',
                    'white',
                ),
            )[0];

        const labels = (svg: string) =>
            [
                ...svg.matchAll(
                    /<text[^>]*font-family="JetBrains Mono"[^>]*letter-spacing="2"[^>]*>([^<]*)</g,
                ),
            ].map((match) => match[1]);

        it('opens with the run distance and time in mono above the first bar', () => {
            for (const run of ['easy', 'long', 'eight', 'four'] as const) {
                const svg = renderSticker(
                    printFacts(
                        splitFacts(run, { km: '9.65', time: '50:32' }),
                        ALL_FACTS,
                    ),
                    'splitbars',
                    'white',
                );
                const summary =
                    /<text x="[^"]+" y="([^"]+)"[^>]*JetBrains Mono[^>]*>(?:\d+ × \d+ m · )?9\.65 km · 50:32</.exec(
                        svg,
                    );
                const firstPace =
                    /<text x="[^"]+" y="([^"]+)" font-family="Fraunces"/.exec(
                        svg,
                    );

                expect(summary, run).not.toBeNull();
                expect(Number(summary?.[1]), run).toBeLessThan(
                    Number(firstPace?.[1]),
                );
            }
        });

        it('names the session first when every rep is the same length', () => {
            expect(summaryOf('eight', '9.65', '50:32')).toBe(
                '6 × 800 m · 9.65 km · 50:32',
            );
            expect(summaryOf('four', '10.50', '55:27')).toBe(
                '12 × 400 m · 10.50 km · 55:27',
            );
            expect(summaryOf('easy', '6.40', '39:29')).toBe('6.40 km · 39:29');
        });

        it('drops the session and labels each rep by its length when the reps differ', () => {
            const svg = sticker('pyramid');

            expect(summaryOf('pyramid', '7.20', '47:24')).toBe(
                '7.20 km · 47:24',
            );
            expect(labels(svg)).toEqual([
                'WU',
                '400 m',
                '800 m',
                '1.2 km',
                '800 m',
                '400 m',
                'CD',
            ]);
            expect(labels(sticker('eight'))).toEqual([
                'WU',
                '1',
                '2',
                '3',
                '4',
                '5',
                '6',
                'CD',
            ]);
        });

        it('names a timed session by its minutes, and a mixed-time one by each rep time', () => {
            expect(summaryOf('timed', '10.20', '52:10')).toBe(
                '4 × 4 min · 10.20 km · 52:10',
            );
            expect(summaryOf('timePyramid', '8.10', '41:20')).toBe(
                '8.10 km · 41:20',
            );
            expect(labels(sticker('timed'))).toEqual([
                'WU',
                '1',
                '2',
                '3',
                '4',
                'CD',
            ]);
            expect(labels(sticker('timePyramid'))).toEqual([
                'WU',
                '60 s',
                '2 min',
                '3 min',
                '2 min',
                '60 s',
                'CD',
            ]);
            expect(perKm(sticker('timePyramid'))).toHaveLength(7);
        });

        it('sets more than twenty reps in three columns, every rep on its own row, inside its box', () => {
            const svg = sticker('many');
            const lefts = [
                ...svg.matchAll(
                    /<text x="([^"]+)" y="[^"]+" font-family="JetBrains Mono"[^>]*letter-spacing="2"[^>]*>([^<]*)</g,
                ),
            ].map((match) => ({ x: Number(match[1]), label: match[2] }));
            const columns = [...new Set(lefts.map(({ x }) => x))].sort(
                (a, b) => a - b,
            );
            const ys = [
                ...svg.matchAll(
                    /<text x="[^"]+" y="([^"]+)" font-family="Fraunces"/g,
                ),
            ].map((match) => Number(match[1]));

            expect(paces(svg)).toHaveLength(27);
            expect(perKm(svg)).toHaveLength(27);
            expect(columns).toHaveLength(3);
            expect(columns[0]).toBeLessThan(STICKER_BOX / 3);
            expect(columns[2]).toBeGreaterThan(STICKER_BOX / 2);
            expect(Math.max(...ys)).toBeLessThan(STICKER_BOX - 100);
            expect(
                lefts.filter(({ label }) => /^\d+$/.test(label ?? '')),
            ).toHaveLength(25);
        });

        it('keeps three-column bars at least a third of their column, and the fastest-row caret inside the box', () => {
            const svg = sticker('many');
            const bars = shapes(svg)
                .filter((d) => d.includes('h') && !d.includes('h60v'))
                .map((d) => Number(/h([\d.]+)v/.exec(d)?.[1]));
            const caret = shapes(svg).find((d) => d.includes('L')) ?? '';
            const xs = [...caret.matchAll(/[ML]([\d.]+),/g)].map((match) =>
                Number(match[1]),
            );

            expect(Math.max(...bars)).toBeGreaterThanOrEqual(380 * 0.3);
            expect(xs).toHaveLength(3);
            expect(Math.max(...xs)).toBeLessThanOrEqual(STICKER_BOX - 12);
        });

        it('sets a three-column figure no smaller than 70% of the two-column one', () => {
            const figure = (run: 'four' | 'many') =>
                Math.max(
                    ...[
                        ...sticker(run).matchAll(
                            /font-family="Fraunces" font-size="([^"]+)"/g,
                        ),
                    ].map((match) => Number(match[1])),
                );

            expect(figure('many') / figure('four')).toBeGreaterThanOrEqual(0.7);
        });

        it('sets the /km unit at 0.55 of the pace figure and the summary above 36', () => {
            for (const run of ['easy', 'eight', 'four', 'pyramid'] as const) {
                const svg = sticker(run);
                const sizes = (pattern: RegExp) =>
                    [...svg.matchAll(pattern)].map((match) => Number(match[1]));
                const units = sizes(
                    /font-family="JetBrains Mono" font-size="([^"]+)"[^>]*>\/km</g,
                );
                const figures = sizes(
                    /font-family="Fraunces" font-size="([^"]+)"/g,
                );
                const summary = sizes(
                    /font-family="JetBrains Mono" font-size="([^"]+)"/g,
                )[0];

                expect(units, run).toHaveLength(figures.length);
                units.forEach((unit, i) => {
                    expect(unit / (figures[i] ?? 1), run).toBeCloseTo(0.55, 2);
                });
                expect(summary, run).toBeGreaterThan(36);
            }
        });

        it('marks every pace figure /km, in splits mode, reps mode and two columns', () => {
            for (const run of [
                'easy',
                'long',
                'eight',
                'four',
                'pyramid',
            ] as const) {
                const svg = sticker(run);

                expect(perKm(svg), run).toHaveLength(paces(svg).length);
            }
        });

        it('draws no rect', () => {
            for (const run of [
                'easy',
                'long',
                'eight',
                'four',
                'pyramid',
            ] as const) {
                expect(sticker(run)).not.toContain('<rect');
            }
        });

        it('sets every glyph in one ink, with nothing behind them', () => {
            for (const ink of STICKER_INKS) {
                const svg = sticker('eight', ink);

                expect(fills(svg), ink).toEqual(
                    new Set([ink === 'white' ? WHITE : INK, HORIZON]),
                );
                expect(svg, ink).not.toMatch(
                    /<rect|<filter|<image|fill-opacity|stroke-opacity/,
                );
            }
        });

        it('draws nothing without splits', () => {
            expect(
                renderSticker(
                    printFacts(
                        makeCardFacts({
                            splits: null,
                            splits_unavailable: 'under 3 km',
                        }),
                        ALL_FACTS,
                    ),
                    'splitbars',
                    'white',
                ),
            ).not.toContain('<text');
        });
    });
});

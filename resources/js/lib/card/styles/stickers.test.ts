import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { NEUTRAL_FACE } from '@/components/temari/TemariMascot';
import { MARK_ARCS } from '@/components/TemariMark';
import { printFacts } from '@/lib/card/facts';
import { HORIZON, INK, WHITE } from '@/lib/card/palette';
import { renderSticker, STICKER_BOX } from '@/lib/card/styles/stickers';
import { measure, resetMeasureContext } from '@/lib/card/svg';
import {
    ALL_FACTS,
    STICKER_INKS,
    STICKER_STYLES,
    type CardFactsPayload,
    type RunForm,
} from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';
import { offCard, overlaps } from '@/test/cardLayout';
import { stubBrowserTextMetrics } from '@/test/cardMetrics';
import { SPLIT_RUNS, splitFacts } from '@/test/splitRuns';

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

const EIGHT = 'a tempo that turned into a harder workout.';
const EIGHTY =
    'Seven 400 m reps on a warm morning, every one inside 1:41, and the last came back quicker than the first. The recoveries stayed honest at 90 seconds, which is where most sessions fall apart and the numbers start to lie. The fifth rep was the only wobble, two seconds slow, and the sixth fixed it fast. That is a session run with control rather than hope, and it leaves enough in the legs for the long run on Sunday.';

const inks = (svg: string) =>
    new Set(
        [...svg.matchAll(/(?:fill|stroke)="(#[0-9a-f]{6})"/g)].map(
            (match) => match[1],
        ),
    );

const textsOf = (svg: string) =>
    [...svg.matchAll(/<text x="([^"]+)" y="([^"]+)"[^>]*>([^<]*)</g)].map(
        (match) => ({
            x: Number(match[1]),
            y: Number(match[2]),
            value: match[3] ?? '',
        }),
    );

const values = (svg: string) => textsOf(svg).map((each) => each.value);

beforeEach(() => stubBrowserTextMetrics());

afterEach(() => {
    vi.restoreAllMocks();
    resetMeasureContext();
});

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

    it('keeps every sticker inside its box and no text over another, however long the values', () => {
        const long: Partial<CardFactsPayload> = {
            km: '101.3',
            time: '23:39:54',
            pace: '104:05',
            heart_rate: '204',
            kind: 'intervals',
            flavor: EIGHTY,
            place: 'Taman Nasional Bromo Tengger Semeru Barat, Kabupaten Probolinggo, Jawa Timur, Indonesia',
        };
        const runs: Array<[string, CardFactsPayload]> = [
            ...FORMS.map((form): [string, CardFactsPayload] => [
                form,
                makeCardFacts({ form, flavor: LINE }),
            ]),
            ['long values', makeCardFacts(long)],
            ['a long record', makeCardFacts({ ...long, form: 'pr' })],
            ['no route', makeCardFacts({ ...long, polyline: null })],
            ...(Object.keys(SPLIT_RUNS) as Array<keyof typeof SPLIT_RUNS>).map(
                (run): [string, CardFactsPayload] => [run, splitFacts(run)],
            ),
        ];

        for (const style of STICKER_STYLES) {
            for (const [name, payload] of runs) {
                const svg = renderSticker(
                    printFacts(payload, ALL_FACTS),
                    style,
                    'white',
                );

                expect(offCard(svg), `${style}/${name}`).toEqual([]);
                expect(overlaps(svg), `${style}/${name}`).toEqual([]);
                expect(svg, `${style}/${name}`).not.toMatch(/width="-/);
            }
        }
    });

    it('sets one ink, with lime only on the ring and the fastest bar', () => {
        for (const [ink, hex] of [
            ['white', WHITE],
            ['black', INK],
        ] as const) {
            for (const style of STICKER_STYLES) {
                const lime = style === 'ring' || style === 'splitbars';

                expect(
                    inks(renderSticker(facts(), style, ink)),
                    `${style}/${ink}`,
                ).toEqual(new Set(lime ? [hex, HORIZON] : [hex]));
            }
        }
    });

    it("signs every sticker with temari's mark and name under everything else", () => {
        for (const style of STICKER_STYLES) {
            const svg = renderSticker(facts(), style, 'white');
            const all = textsOf(svg);
            const name = all.find((each) => each.value === 'temari')!;

            expect(svg.split(MARK_ARCS.outer), style).toHaveLength(2);
            for (const each of all) {
                expect(each.y, `${style}/${each.value}`).toBeLessThanOrEqual(
                    name.y,
                );
            }
        }
    });

    it('puts nothing behind the glyphs: no plate, filter or shadow', () => {
        for (const style of STICKER_STYLES) {
            const svg = renderSticker(facts(), style, 'white');

            expect(svg, style).not.toMatch(/<filter|feDropShadow|<image/);
            if (style !== 'splitbars') {
                expect(svg, style).not.toContain('<rect');
            }
        }
    });

    it('rings the route over the figure and its facts, or temari without a route', () => {
        const svg = renderSticker(facts(), 'ring', 'white');

        expect(values(svg)).toEqual([
            '5.3',
            'km',
            '32:18',
            '6:07/km',
            '142 bpm',
            'temari',
        ]);
        expect(svg).not.toContain(NEUTRAL_FACE.smile);
        expect(renderSticker(facts('nogps'), 'ring', 'white')).toContain(
            NEUTRAL_FACE.smile,
        );
        expect(values(renderSticker(facts('race'), 'ring', 'white'))[0]).toBe(
            '32:18',
        );
    });

    it('stacks distance, pace and time as three numbers, without a pace it lacks', () => {
        expect(values(renderSticker(facts(), 'stats', 'white'))).toEqual([
            'distance',
            '5.3',
            'km',
            'pace',
            '6:07',
            '/km',
            'time',
            '32:18',
            'temari',
        ]);
        expect(
            values(
                renderSticker(
                    printFacts(makeCardFacts({ pace: null }), ALL_FACTS),
                    'stats',
                    'white',
                ),
            ),
        ).not.toContain('pace');
    });

    it('sets one big distance over the name and what the run was', () => {
        expect(values(renderSticker(facts(), 'figure', 'white'))).toEqual([
            '5.3',
            'km',
            'temari',
            'easy run · 32:18',
        ]);
    });

    it('sets the place on two lines under the route, and none without one', () => {
        const at = (place: string | null) =>
            values(
                renderSticker(
                    printFacts(makeCardFacts({ place }), ALL_FACTS),
                    'trace',
                    'white',
                ),
            );

        expect(at('Gelora Bung Karno, Jakarta')).toEqual([
            'gelora bung karno',
            'jakarta',
            'temari',
        ]);
        expect(at(null)).toEqual(['temari']);
        expect(values(renderSticker(facts('nogps'), 'trace', 'white'))).toEqual(
            [],
        );
    });

    it('draws the same sticker at a larger scale for the crop', () => {
        const svg = renderSticker(facts(), 'figure', 'black', 2);

        expect(svg).toContain(
            `width="${STICKER_BOX * 2}" height="${STICKER_BOX * 2}" viewBox="0 0 ${STICKER_BOX * 2} ${STICKER_BOX * 2}"`,
        );
        expect(svg).toContain('transform="scale(2)"');
    });

    describe("temari's line", () => {
        const FONT = { weight: 650 };

        const rowsOf = (svg: string) => {
            const words = [
                ...svg.matchAll(
                    /<text x="([\d.-]+)" y="([\d.-]+)" font-family="Plus Jakarta Sans" font-size="([\d.]+)" font-weight="650"[^>]*>([^<]*)</g,
                ),
            ].map((match) => ({
                x: Number(match[1]),
                y: Number(match[2]),
                size: Number(match[3]),
                value: match[4] ?? '',
            }));
            const rows = new Map<number, typeof words>();
            for (const word of words) {
                rows.set(word.y, [...(rows.get(word.y) ?? []), word]);
            }

            return [...rows.values()].map((row) => {
                const last = row.at(-1)!;

                return {
                    x: row[0]!.x,
                    y: row[0]!.y,
                    size: row[0]!.size,
                    value: row.map((word) => word.value).join(' '),
                    right: last.x + measure(last.value, last.size, FONT),
                };
            });
        };

        it('is tested at the caption ceiling of 80 words in four sentences', () => {
            expect(EIGHTY.split(' ')).toHaveLength(80);
            expect(EIGHTY.split(/(?<=[.!?])\s+/)).toHaveLength(4);
        });

        it('sets a short caption at the full size', () => {
            for (const ink of STICKER_INKS) {
                const rows = rowsOf(
                    renderSticker(facts('easy', EIGHT), 'line', ink),
                );

                expect(rows.map((row) => row.value).join(' ')).toBe(EIGHT);
                expect(rows[0]?.size).toBe(62);
            }
        });

        it('keeps every word of an 80-word paragraph inside its box', () => {
            const rows = rowsOf(
                renderSticker(facts('easy', EIGHTY), 'line', 'white'),
            );

            expect(rows.map((row) => row.value).join(' ')).toBe(EIGHTY);
            expect(rows.at(-1)!.y).toBeLessThan(STICKER_BOX);
        });

        it('justifies every row to one right edge but the last, which stays ragged', () => {
            const rows = rowsOf(
                renderSticker(facts('easy', EIGHTY), 'line', 'white'),
            );
            const edge = rows[0]!.right;

            for (const row of rows.slice(0, -1)) {
                expect(row.x).toBe(rows[0]!.x);
                expect(row.right).toBeCloseTo(edge, 0);
            }
            expect(rows.at(-1)!.right).toBeLessThan(edge);
        });
    });

    it("draws nothing for temari's line when the run has none", () => {
        expect(
            renderSticker(facts('easy', null), 'line', 'white'),
        ).not.toContain('<text');
    });

    describe('splits', () => {
        const sticker = (
            run: keyof typeof SPLIT_RUNS,
            overrides: Partial<CardFactsPayload> = {},
        ) =>
            renderSticker(
                printFacts(
                    splitFacts(run, {
                        km: '9.6',
                        time: '50:32',
                        ...overrides,
                    }),
                    ALL_FACTS,
                ),
                'splitbars',
                'white',
            );

        const bars = (svg: string) =>
            [
                ...svg.matchAll(
                    /<rect x="([^"]+)" y="([^"]+)" width="([^"]+)" height="([^"]+)" rx="[^"]+" fill="([^"]+)"(?: fill-opacity="([^"]+)")?/g,
                ),
            ].map((match) => ({
                x: Number(match[1]),
                width: Number(match[3]),
                fill: match[5],
                opacity: match[6] ?? null,
            }));

        const recoveries = (svg: string) =>
            bars(svg).filter((bar) => bar.opacity === '0.5');

        const paces = (svg: string) =>
            values(svg).filter((value) => /^\d:\d\d$/.test(value));

        const notes = (svg: string) =>
            values(svg)
                .slice(1, -1)
                .filter((value) => !/^\d:\d\d$/.test(value));

        it('starts every bar in line with the heading and the name, its pace after its end', () => {
            for (const run of ['easy', 'long', 'eight', 'pyramid'] as const) {
                const svg = sticker(run);
                const all = textsOf(svg);

                expect(new Set(bars(svg).map((bar) => bar.x)), run).toEqual(
                    new Set([all[0]!.x]),
                );
                const rows = bars(svg).filter((bar) => bar.opacity !== '0.5');
                const paceTexts = all.filter((each) =>
                    /^\d:\d\d$/.test(each.value),
                );
                expect(paceTexts, run).toHaveLength(rows.length);
                rows.forEach((bar, i) => {
                    expect(paceTexts[i]!.x, run).toBeGreaterThan(
                        bar.x + bar.width,
                    );
                });
            }
        });

        it('opens with the session, the distance and the time', () => {
            expect(values(sticker('easy'))[0]).toBe('9.6 km · 50:32');
            expect(values(sticker('eight'))[0]).toBe(
                '6 × 800 m · 9.6 km · 50:32',
            );
            expect(values(sticker('timed'))[0]).toBe(
                '4 × 4 min · 9.6 km · 50:32',
            );
            expect(values(sticker('pyramid'))[0]).toBe('9.6 km · 50:32');
        });

        it('lights the fastest row alone and fades the warm-up and cool-down', () => {
            const list = bars(sticker('eight')).filter(
                (bar) => bar.opacity !== '0.5',
            );

            expect(list.map((bar) => bar.fill === HORIZON)).toEqual([
                false,
                false,
                false,
                false,
                false,
                false,
                true,
                false,
            ]);
            expect(list.map((bar) => bar.opacity)).toEqual([
                '0.45',
                null,
                null,
                null,
                null,
                null,
                null,
                '0.45',
            ]);
        });

        it('names only the rows their pace does not, and never numbers a rep', () => {
            expect(notes(sticker('eight'))).toEqual(['warm-up', 'cool-down']);
            expect(notes(sticker('timed'))).toEqual(['warm-up', 'cool-down']);
            expect(notes(sticker('pyramid'))).toEqual([
                'warm-up',
                '400 m',
                '800 m',
                '1.2 km',
                '800 m',
                '400 m',
                'cool-down',
            ]);
            expect(notes(sticker('timePyramid'))).toEqual([
                'warm-up',
                '60 s',
                '2 min',
                '3 min',
                '2 min',
                '60 s',
                'cool-down',
            ]);
        });

        it('numbers the kms of a short race and gives a long one its km ranges', () => {
            expect(notes(sticker('easy'))).toEqual([
                'km 1',
                'km 2',
                'km 3',
                'km 4',
                'km 5',
                'km 6',
                '6.4 km',
            ]);
            expect(notes(sticker('long')).slice(0, 2)).toEqual([
                'km 1–3',
                'km 4–6',
            ]);
            expect(paces(sticker('long'))).toHaveLength(8);
        });

        it('draws each recovery as a short thin line between the reps', () => {
            const svg = sticker('eight');

            expect(recoveries(svg)).toHaveLength(5);
            expect(new Set(recoveries(svg).map((bar) => bar.width)).size).toBe(
                1,
            );
            expect(recoveries(sticker('easy'))).toHaveLength(0);
        });

        it.each([
            ['eight', 1, 8],
            ['four', 2, 14],
            ['many', 3, 27],
        ] as const)(
            'sets %s in %i column(s), every bar flush left in its own',
            (run, columns, rows) => {
                const svg = sticker(run);
                const lefts = new Set(bars(svg).map((bar) => bar.x));

                expect(lefts.size).toBe(columns);
                expect(paces(svg)).toHaveLength(rows);
                expect(
                    Math.max(...bars(svg).map((bar) => bar.width)),
                ).toBeGreaterThan(100);
            },
        );

        it('draws nothing without splits', () => {
            expect(
                sticker('easy', {
                    splits: null,
                    splits_unavailable: 'under 3 km',
                }),
            ).not.toContain('<text');
        });
    });
});

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import {
    buildCardSvg,
    contentBox,
    printKey,
    printsFact,
    printTargets,
    renderPrint,
    resetEmbeddedFonts,
    STICKER_MARGIN,
    stickerCrop,
} from '@/lib/card/print';
import { captionGap, frame } from '@/lib/card/styles/parts';
import { resetMeasureContext } from '@/lib/card/svg';
import {
    ALL_FACTS,
    CARD_ASPECTS,
    CARD_STYLES,
    CARD_WIDTH,
    cardHeight,
    STICKER_LONG_SIDE,
    STICKER_STYLES,
    type CardAspect,
    type CardStyle,
    type CardFactsPayload,
    type PrintTarget,
    type RunForm,
} from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';
import {
    captionClearance,
    captionFaults,
    printedCaption,
} from '@/test/cardLayout';
import { stubBrowserTextMetrics } from '@/test/cardMetrics';
import { splitFacts } from '@/test/splitRuns';

const card = (style: CardStyle, aspect: CardAspect): PrintTarget => ({
    kind: 'card',
    style,
    aspect,
});

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];

const NO_FACTS = {
    hr: false,
    elevation: false,
    weather: false,
    badges: false,
    flavor: false,
};

const forForm = (form: RunForm) =>
    makeCardFacts({
        form,
        polyline: form === 'nogps' ? null : makeCardFacts().polyline,
        race_name: form === 'race' ? 'JAKARTA CITY 10K' : null,
        race_distance: form === 'race' ? '10K' : null,
    });

describe('card svg', () => {
    it('draws every style, form and aspect at the export size', () => {
        for (const style of CARD_STYLES) {
            for (const form of FORMS) {
                for (const aspect of CARD_ASPECTS) {
                    const svg = buildCardSvg(
                        forForm(form),
                        ALL_FACTS,
                        style,
                        aspect,
                    );

                    expect(svg, `${style}/${form}/${aspect}`).toContain(
                        `width="${CARD_WIDTH}" height="${cardHeight(aspect)}" viewBox="0 0 ${CARD_WIDTH} ${cardHeight(aspect)}"`,
                    );
                }
            }
        }
    });

    it('sets the caption rows with the wonky alternates off and no other Fraunces text', () => {
        stubBrowserTextMetrics();
        const caption =
            'you turned a stepping-stone tempo into a harder workout.';
        const style = `style="font-variation-settings:'WONK' 0"`;

        let unvaried = 0;
        for (const cardStyle of CARD_STYLES) {
            for (const aspect of CARD_ASPECTS) {
                const svg = buildCardSvg(
                    makeCardFacts({ flavor: caption }),
                    ALL_FACTS,
                    cardStyle,
                    aspect,
                );
                const fraunces = [
                    ...svg.matchAll(
                        /<text [^>]*font-family="Fraunces"[^>]*>([^<]*)</g,
                    ),
                ];
                const rows = fraunces.filter((match) =>
                    caption.includes(match[1] ?? '\0'),
                );
                const others = fraunces.filter(
                    (match) => !rows.includes(match),
                );

                expect(rows.length, `${cardStyle}/${aspect}`).toBeGreaterThan(
                    0,
                );
                unvaried += others.length;
                for (const match of rows) {
                    expect(match[0], `${cardStyle}/${aspect}`).toContain(style);
                }
                for (const match of others) {
                    expect(match[0], `${cardStyle}/${aspect}`).not.toContain(
                        'font-variation-settings',
                    );
                }
            }
        }
        expect(unvaried).toBeGreaterThan(0);
        vi.restoreAllMocks();
        resetMeasureContext();
    });

    it('never captions a block it has no value for, with any chip set', () => {
        for (const options of [ALL_FACTS, NO_FACTS]) {
            for (const style of CARD_STYLES) {
                for (const form of FORMS) {
                    for (const aspect of CARD_ASPECTS) {
                        const svg = buildCardSvg(
                            forForm(form),
                            options,
                            style,
                            aspect,
                        );

                        // An empty text node is what a labelled void looks like
                        // once the SVG is written out.
                        expect(svg, `${style}/${form}/${aspect}`).not.toContain(
                            '></text>',
                        );
                    }
                }
            }
        }
    });

    it('knows which facts a style leaves off at an aspect, so their chips can hide', () => {
        expect(printsFact(card('broadsheet', 'feed'), 'badges')).toBe(false);
        expect(printsFact(card('broadsheet', 'story'), 'badges')).toBe(true);
        expect(printsFact(card('topo', 'feed'), 'hr')).toBe(false);
        expect(printsFact(card('topo', 'feed'), 'elevation')).toBe(false);
        expect(printsFact(card('topo', 'feed'), 'badges')).toBe(false);
        expect(printsFact(card('topo', 'story'), 'hr')).toBe(true);
        expect(printsFact(card('ticket', 'feed'), 'badges')).toBe(true);
        expect(printsFact(card('splits', 'story'), 'badges')).toBe(false);
        expect(printsFact(card('splits', 'feed'), 'badges')).toBe(false);
        expect(printsFact(card('splits', 'feed'), 'flavor')).toBe(true);
    });

    it('keys a print by its style, aspect and facts, and nothing else', () => {
        expect(printKey(card('ticket', 'story'), ALL_FACTS)).toBe(
            'card:ticket:story:1:1:1:1:1',
        );
        expect(
            printKey(card('ticket', 'story'), { ...ALL_FACTS, flavor: false }),
        ).not.toBe(printKey(card('ticket', 'story'), ALL_FACTS));
        expect(
            printKey(card('ticket', 'story'), { ...ALL_FACTS, hr: false }),
        ).not.toBe(printKey(card('ticket', 'story'), ALL_FACTS));
        expect(printKey(card('ticket', 'feed'), ALL_FACTS)).not.toBe(
            printKey(card('ticket', 'story'), ALL_FACTS),
        );
        expect(
            printKey(card('broadsheet', 'feed'), {
                ...ALL_FACTS,
                badges: false,
            }),
        ).toBe(printKey(card('broadsheet', 'feed'), ALL_FACTS));
    });
});

describe('stickers', () => {
    const sticker: PrintTarget = {
        kind: 'sticker',
        style: 'stats',
        ink: 'white',
    };

    it('follows none of the fact chips, so no chip shows for a sticker', () => {
        for (const key of Object.keys(ALL_FACTS) as Array<
            keyof typeof ALL_FACTS
        >) {
            expect(printsFact(sticker, key)).toBe(false);
        }
    });

    it('lists every print of a kind at the current aspect or ink', () => {
        expect(printTargets(makeCardFacts(), 'card', 'feed', 'black')).toEqual(
            CARD_STYLES.map((style) => ({
                kind: 'card',
                style,
                aspect: 'feed',
            })),
        );
        expect(
            printTargets(
                makeCardFacts({ flavor: 'Held the line.' }),
                'sticker',
                'feed',
                'black',
            ),
        ).toEqual(
            STICKER_STYLES.map((style) => ({
                kind: 'sticker',
                style,
                ink: 'black',
            })),
        );
    });

    it('offers the one-liner sticker only when the run has a flavor line', () => {
        const styles = (flavor: string | null) =>
            printTargets(
                makeCardFacts({ flavor }),
                'sticker',
                'story',
                'white',
            ).map((target) => target.style);

        expect(styles(null)).toEqual([
            'stats',
            'route',
            'figure',
            'trace',
            'splitbars',
        ]);
        expect(styles('Held the line.')).toEqual([
            'stats',
            'route',
            'figure',
            'trace',
            'line',
            'splitbars',
        ]);
    });

    it('offers no route-led sticker for a run with no drawable route', () => {
        for (const polyline of [null, '']) {
            expect(
                printTargets(
                    makeCardFacts({ polyline }),
                    'sticker',
                    'story',
                    'white',
                ).map((target) => target.style),
            ).toEqual(['stats', 'figure', 'splitbars']);
        }
        expect(
            printTargets(
                makeCardFacts({ polyline: null }),
                'card',
                'story',
                'white',
            ),
        ).toHaveLength(CARD_STYLES.length);
    });

    it('leaves the splits style of either kind out when the run has no splits, for the popup to grey out', () => {
        const off = makeCardFacts({
            splits: null,
            splits_unavailable: 'under 3 km',
        });
        const styles = (kind: 'card' | 'sticker') =>
            printTargets(off, kind, 'story', 'white').map(
                (target) => target.style,
            );

        expect(styles('card')).toEqual(['broadsheet', 'ticket', 'topo']);
        expect(styles('sticker')).not.toContain('splitbars');
        expect(
            printTargets(
                makeCardFacts({ splits: { mode: 'splits', segments: [] } }),
                'card',
                'story',
                'white',
            ).map((target) => target.style),
        ).not.toContain('splits');
    });

    it('keys a sticker by its kind, style and ink, and not by facts it never prints', () => {
        expect(printKey(sticker, ALL_FACTS)).toBe(
            'sticker:stats:white:0:0:0:0:0',
        );
        expect(printKey(sticker, { ...ALL_FACTS, hr: false })).toBe(
            printKey(sticker, ALL_FACTS),
        );
        expect(printKey({ ...sticker, ink: 'black' }, ALL_FACTS)).not.toBe(
            printKey(sticker, ALL_FACTS),
        );
        expect(printKey({ ...sticker, style: 'figure' }, ALL_FACTS)).not.toBe(
            printKey(sticker, ALL_FACTS),
        );
    });
});

describe('the sticker crop', () => {
    function rgba(
        width: number,
        height: number,
        inked: Array<[number, number]>,
    ) {
        const data = new Uint8ClampedArray(width * height * 4);
        for (const [x, y] of inked) data[(y * width + x) * 4 + 3] = 1;
        return data;
    }

    it('finds the box round every pixel with any alpha', () => {
        expect(
            contentBox(
                rgba(10, 8, [
                    [2, 3],
                    [6, 5],
                    [4, 4],
                ]),
                10,
                8,
            ),
        ).toEqual({
            x: 2,
            y: 3,
            width: 5,
            height: 3,
        });
        expect(contentBox(rgba(4, 4, [[0, 0]]), 4, 4)).toEqual({
            x: 0,
            y: 0,
            width: 1,
            height: 1,
        });
    });

    it('finds nothing on a fully transparent canvas', () => {
        expect(contentBox(rgba(6, 6, []), 6, 6)).toBeNull();
    });

    it('scales a wide sticker to the long side inside a clear margin', () => {
        const crop = stickerCrop({ x: 300, y: 200, width: 1600, height: 1000 });

        expect(crop.width).toBe(STICKER_LONG_SIDE);
        expect(crop.inner).toEqual({
            x: STICKER_MARGIN,
            y: STICKER_MARGIN,
            width: 1032,
            height: 645,
        });
        expect(crop.height).toBe(645 + STICKER_MARGIN * 2);
    });

    it('scales a block one-liner to the long side with the same margin', () => {
        const crop = stickerCrop({ x: 200, y: 200, width: 1120, height: 614 });

        expect(crop.width).toBe(STICKER_LONG_SIDE);
        expect(crop.inner).toEqual({
            x: STICKER_MARGIN,
            y: STICKER_MARGIN,
            width: 1032,
            height: 566,
        });
        expect(crop.height).toBe(566 + STICKER_MARGIN * 2);
    });

    it('scales a tall sticker the same way, so its height is the long side', () => {
        const crop = stickerCrop({ x: 0, y: 0, width: 800, height: 1800 });

        expect(crop.height).toBe(STICKER_LONG_SIDE);
        expect(crop.width).toBe(459 + STICKER_MARGIN * 2);
    });

    it('keeps every corner of the file outside the drawn content', () => {
        for (const box of [
            { x: 0, y: 0, width: 2400, height: 2400 },
            { x: 10, y: 10, width: 40, height: 900 },
        ]) {
            const { width, height, inner } = stickerCrop(box);
            for (const [cx, cy] of [
                [0, 0],
                [width - 1, 0],
                [0, height - 1],
                [width - 1, height - 1],
            ] as const) {
                const inside =
                    cx >= inner.x &&
                    cx < inner.x + inner.width &&
                    cy >= inner.y &&
                    cy < inner.y + inner.height;
                expect(inside).toBe(false);
            }
        }
    });
});

describe('rasterising', () => {
    let drawn: string;
    let fontsResolved: boolean;

    beforeEach(() => {
        resetEmbeddedFonts();
        drawn = '';
        fontsResolved = false;

        vi.stubGlobal('fetch', async () => ({
            ok: true,
            arrayBuffer: async () => new Uint8Array([1, 2, 3]).buffer,
        }));
        vi.spyOn(URL, 'createObjectURL').mockImplementation((blob) => {
            if (blob instanceof Blob && blob.type.startsWith('image/svg')) {
                void blob.text().then((body) => {
                    drawn = body;
                });
            }
            return 'blob:stub';
        });
        vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
        Object.defineProperty(document, 'fonts', {
            configurable: true,
            value: {
                ready: Promise.resolve().then(() => {
                    fontsResolved = true;
                }),
            },
        });
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
            drawImage: vi.fn(),
            measureText: (value: string) => ({ width: value.length * 600 }),
        } as never);
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(
            (callback) => callback(new Blob(['png'], { type: 'image/png' })),
        );
        // jsdom never loads an image; fire the handler the next tick instead.
        Object.defineProperty(globalThis.Image.prototype, 'src', {
            configurable: true,
            set(this: HTMLImageElement) {
                setTimeout(() => this.onload?.(new Event('load')), 0);
            },
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        resetMeasureContext();
    });

    it('waits for the page fonts before it measures and draws', async () => {
        const print = await renderPrint(
            makeCardFacts(),
            ALL_FACTS,
            card('broadsheet', 'story'),
        );

        expect(fontsResolved).toBe(true);
        expect(print.width).toBe(CARD_WIDTH);
        expect(print.height).toBe(1920);
        expect(print.blob.type).toBe('image/png');
    });

    it('carries the faces inside the file, since an <img> SVG has no page fonts', async () => {
        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket', 'feed'));

        expect(drawn).toContain('@font-face');
        expect(drawn).toContain("font-family:'JetBrains Mono'");
        expect(drawn).toContain('data:font/woff2;base64,');
    });

    it('embeds the Fraunces italic face that carries the WONK axis', async () => {
        const fetched: string[] = [];
        vi.stubGlobal('fetch', async (url: string) => {
            fetched.push(url);

            return {
                ok: true,
                arrayBuffer: async () => new Uint8Array([1, 2, 3]).buffer,
            };
        });

        await renderPrint(
            makeCardFacts(),
            ALL_FACTS,
            card('broadsheet', 'story'),
        );

        const fraunces = fetched.filter((url) => url.includes('fraunces'));
        expect(fraunces).toHaveLength(1);
        expect(fraunces[0]).toContain('fraunces-latin-full-italic.woff2');
    });

    it('hands back a png at the aspect size for every style, form and aspect', async () => {
        for (const style of CARD_STYLES) {
            for (const form of FORMS) {
                for (const aspect of CARD_ASPECTS) {
                    const print = await renderPrint(
                        forForm(form),
                        ALL_FACTS,
                        card(style, aspect),
                    );

                    expect(
                        [print.width, print.height, print.blob.type],
                        `${style}/${form}/${aspect}`,
                    ).toEqual([CARD_WIDTH, cardHeight(aspect), 'image/png']);
                }
            }
        }
    });

    it('still draws when the faces cannot be fetched', async () => {
        vi.stubGlobal('fetch', async () => {
            throw new Error('offline');
        });
        resetEmbeddedFonts();

        const print = await renderPrint(
            makeCardFacts(),
            ALL_FACTS,
            card('broadsheet', 'feed'),
        );

        expect(print.blob.type).toBe('image/png');
        expect(drawn).not.toContain('@font-face');
    });

    it('fetches the faces again on the next print after a failed fetch', async () => {
        const fetchFaces = vi
            .fn()
            .mockRejectedValueOnce(new Error('offline'))
            .mockResolvedValue({
                ok: true,
                arrayBuffer: async () => new Uint8Array([1, 2, 3]).buffer,
            });
        vi.stubGlobal('fetch', fetchFaces);

        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket', 'feed'));
        expect(drawn).not.toContain('@font-face');

        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket', 'feed'));
        await vi.waitFor(() => expect(drawn).toContain('@font-face'));
        expect(fetchFaces.mock.calls.length).toBeGreaterThan(3);
    });

    it('never embeds an error page as a face', async () => {
        vi.stubGlobal('fetch', async () => ({
            ok: false,
            status: 404,
            arrayBuffer: async () =>
                new TextEncoder().encode('<html>not found</html>').buffer,
        }));

        const print = await renderPrint(
            makeCardFacts(),
            ALL_FACTS,
            card('broadsheet', 'feed'),
        );

        expect(print.blob.type).toBe('image/png');
        await vi.waitFor(() => expect(drawn).not.toBe(''));
        expect(drawn).not.toContain('data:font/woff2');
    });

    it('fetches the faces once across prints after a successful fetch', async () => {
        const fetchFaces = vi.fn(async () => ({
            ok: true,
            arrayBuffer: async () => new Uint8Array([1, 2, 3]).buffer,
        }));
        vi.stubGlobal('fetch', fetchFaces);

        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket', 'feed'));
        await renderPrint(makeCardFacts(), ALL_FACTS, card('topo', 'story'));

        expect(fetchFaces).toHaveBeenCalledTimes(3);
    });

    it('rejects when the svg will not load', async () => {
        Object.defineProperty(globalThis.Image.prototype, 'src', {
            configurable: true,
            set(this: HTMLImageElement) {
                setTimeout(() => this.onerror?.(new Event('error')), 0);
            },
        });

        await expect(
            renderPrint(makeCardFacts(), ALL_FACTS, card('topo', 'story')),
        ).rejects.toThrow('svg failed to load');
    });

    it('rejects when the canvas hands back no png', async () => {
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(
            (callback) => callback(null),
        );

        await expect(
            renderPrint(makeCardFacts(), ALL_FACTS, card('ticket', 'story')),
        ).rejects.toThrow('canvas produced no png');
    });

    it('rejects when the canvas has no 2d context', async () => {
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(
            null,
        );

        await expect(
            renderPrint(makeCardFacts(), ALL_FACTS, card('ticket', 'story')),
        ).rejects.toThrow('no 2d context');
    });

    it('crops a sticker to its content and scales it to the long side', async () => {
        const side = 2400;
        const data = new Uint8ClampedArray(side * side * 4);
        for (const [x, y] of [
            [400, 300],
            [1999, 1499],
        ] as const) {
            data[(y * side + x) * 4 + 3] = 255;
        }
        const drawImage = vi.fn();
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
            drawImage,
            getImageData: () => ({ data }),
            measureText: (value: string) => ({ width: value.length * 600 }),
        } as never);

        const print = await renderPrint(makeCardFacts(), ALL_FACTS, {
            kind: 'sticker',
            style: 'stats',
            ink: 'white',
        });

        const expected = stickerCrop({
            x: 400,
            y: 300,
            width: 1600,
            height: 1200,
        });
        expect([print.width, print.height]).toEqual([
            expected.width,
            expected.height,
        ]);
        expect(drawImage).toHaveBeenLastCalledWith(
            expect.anything(),
            400,
            300,
            1600,
            1200,
            STICKER_MARGIN,
            STICKER_MARGIN,
            expected.inner.width,
            expected.inner.height,
        );
        await vi.waitFor(() =>
            expect(drawn).toContain(`width="${side}" height="${side}"`),
        );
    });

    it('rejects a sticker that drew nothing at all', async () => {
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
            drawImage: vi.fn(),
            getImageData: () => ({
                data: new Uint8ClampedArray(2400 * 2400 * 4),
            }),
            measureText: (value: string) => ({ width: value.length * 600 }),
        } as never);

        await expect(
            renderPrint(makeCardFacts(), ALL_FACTS, {
                kind: 'sticker',
                style: 'trace',
                ink: 'black',
            }),
        ).rejects.toThrow('sticker drew nothing');
    });

    it('prints the one-liner sticker whether or not the card chip is on', async () => {
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
            drawImage: vi.fn(),
            getImageData: () => {
                const data = new Uint8ClampedArray(2400 * 2400 * 4);
                data[3] = 255;
                return { data };
            },
            measureText: (value: string) => ({ width: value.length * 600 }),
        } as never);

        await renderPrint(
            makeCardFacts({ flavor: 'Held the line.' }),
            { ...ALL_FACTS, flavor: false },
            { kind: 'sticker', style: 'line', ink: 'white' },
        );

        await vi.waitFor(() =>
            expect(drawn).toMatch(/>Held<.*>the<.*>line\.</),
        );
    });
});

const LONG_CAPTION =
    'Twelve 400s at 3:45 with a 90-second jog between, after a 2 km warm-up. Steady through the first eight, a little quicker over the last four, and the final rep came in quickest of the session. Heart rate settled back under 140 during every recovery, and the cool-down stayed easy.';
const LONG_FIRST_CAPTION =
    'Six 800s at 4:05 with a 2-minute jog between every rep, after a 2 km warm-up on the flat loop, with the first three reps held steady and the last three each a little quicker than the one before. Heart rate stayed under 170. The cool-down was easy.';
const SHORT_CAPTION = 'Twelve 400s at 3:45, the last one quickest.';
const CAPTIONS = [LONG_CAPTION, LONG_FIRST_CAPTION, SHORT_CAPTION];

const CAPTIONED_RUNS: Array<[string, CardFactsPayload]> = [
    ...FORMS.flatMap((form) =>
        (['common', 'uncommon', 'legendary'] as const).map(
            (rarity): [string, CardFactsPayload] => [
                `${form} ${rarity}`,
                { ...forForm(form), rarity },
            ],
        ),
    ),
    ...(['four', 'eight', 'long'] as const).flatMap((run) =>
        (['common', 'legendary'] as const).map(
            (rarity): [string, CardFactsPayload] => [
                `${run} splits ${rarity}`,
                splitFacts(run, { rarity }),
            ],
        ),
    ),
];

const CUT_SPOTS: Array<[CardStyle, CardAspect]> = [
    ['broadsheet', 'story'],
    ['broadsheet', 'feed'],
    ['ticket', 'story'],
];

const cutsCaption = (style: CardStyle, aspect: CardAspect): boolean =>
    CUT_SPOTS.some(([s, a]) => s === style && a === aspect);

function prints(
    payload: CardFactsPayload,
    caption: string | null,
    style: CardStyle,
    aspect: CardAspect,
): string {
    return buildCardSvg(
        { ...payload, flavor: caption },
        ALL_FACTS,
        style,
        aspect,
    );
}

function leadsWithSentences(printed: string, caption: string): boolean {
    return (
        printed === caption ||
        (/[.!?]$/.test(printed) && caption.startsWith(`${printed} `))
    );
}

function cutsFirstSentence(printed: string, caption: string): boolean {
    return (
        printed.endsWith('\u2026') &&
        caption.startsWith(printed.slice(0, -1).trimEnd())
    );
}

describe('a caption on the card', () => {
    beforeEach(() => stubBrowserTextMetrics());
    afterEach(() => {
        vi.restoreAllMocks();
        resetMeasureContext();
    });

    it('is tested at its 50-word ceiling, with a long first sentence, and at a short 8 words', () => {
        expect(LONG_CAPTION.split(' ')).toHaveLength(50);
        expect(LONG_FIRST_CAPTION.split(' ').length).toBeLessThanOrEqual(50);
        expect(LONG_FIRST_CAPTION.split(/(?<=[.!?])\s+/)).toHaveLength(3);
        expect(SHORT_CAPTION.split(' ')).toHaveLength(8);
    });

    it.each(
        CARD_STYLES.flatMap((style) =>
            CARD_ASPECTS.map((aspect): [CardStyle, CardAspect] => [
                style,
                aspect,
            ]),
        ),
    )(
        'sets on the %s %s card, clear of its neighbours, and pushes nothing off it, out of the safe area or onto anything else',
        (style, aspect) => {
            const gap = captionGap(frame(aspect));
            const faults = CAPTIONED_RUNS.flatMap(([name, payload]) =>
                CAPTIONS.flatMap((caption) => {
                    const bare = prints(payload, null, style, aspect);
                    const captioned = prints(payload, caption, style, aspect);
                    const found = captionFaults(
                        bare,
                        captioned,
                        aspect === 'story',
                    );
                    const printed = printedCaption(bare, captioned);
                    const allowed = cutsCaption(style, aspect)
                        ? leadsWithSentences(printed, caption) ||
                          cutsFirstSentence(printed, caption)
                        : printed === caption;
                    if (!allowed) found.push(`printed "${printed}"`);
                    if (found.length === 0) {
                        const { above, below } = captionClearance(
                            bare,
                            captioned,
                        );
                        if (above.gap < gap) {
                            found.push(
                                `${above.gap.toFixed(1)} above the caption, from ${above.label}`,
                            );
                        }
                        if (below.gap < gap) {
                            found.push(
                                `${below.gap.toFixed(1)} below the caption, to ${below.label}`,
                            );
                        }
                    }

                    return found.map(
                        (fault) => `${name}, ${caption.slice(0, 12)}: ${fault}`,
                    );
                }),
            );

            expect(faults.join('\n')).toBe('');
        },
    );

    it.each(CUT_SPOTS)(
        'prints the 50-word caption on the %s %s card as its leading whole sentences, at least the first',
        (style, aspect) => {
            for (const [name, payload] of CAPTIONED_RUNS) {
                const printed = printedCaption(
                    prints(payload, null, style, aspect),
                    prints(payload, LONG_CAPTION, style, aspect),
                );

                expect(
                    leadsWithSentences(printed, LONG_CAPTION),
                    `${name}: ${printed}`,
                ).toBe(true);
            }
        },
    );

    it('cuts a first sentence too long for the room at a word, with an ellipsis', () => {
        const payload = { ...forForm('easy'), rarity: 'uncommon' as const };
        const printed = printedCaption(
            prints(payload, null, 'broadsheet', 'feed'),
            prints(payload, LONG_FIRST_CAPTION, 'broadsheet', 'feed'),
        );

        expect(cutsFirstSentence(printed, LONG_FIRST_CAPTION)).toBe(true);
        expect(printed).not.toMatch(/[,;:.!?]\u2026$/);
        expect(printed.length).toBeLessThan(
            (LONG_FIRST_CAPTION.split(/(?<=[.!?])\s+/)[0] ?? '').length,
        );
    });
});

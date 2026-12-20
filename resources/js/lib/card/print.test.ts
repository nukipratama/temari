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
import { resetMeasureContext } from '@/lib/card/svg';
import {
    ALL_FACTS,
    CARD_STYLES,
    CARD_WIDTH,
    STICKER_STYLES,
    type CardStyle,
    type CardFactsPayload,
    type PrintTarget,
    type RunForm,
} from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';
import { offCard } from '@/test/cardLayout';
import { stubBrowserTextMetrics } from '@/test/cardMetrics';
import { splitFacts } from '@/test/splitRuns';

const card = (style: CardStyle): PrintTarget => ({ kind: 'card', style });

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];

const NO_FACTS = {
    hr: false,
    elevation: false,
    weather: false,
    badges: false,
};

const forForm = (form: RunForm) =>
    makeCardFacts({
        form,
        polyline: form === 'nogps' ? null : makeCardFacts().polyline,
        race_name: form === 'race' ? 'JAKARTA CITY 10K' : null,
        race_distance: form === 'race' ? '10K' : null,
    });

describe('card svg', () => {
    it('draws every style and form 1080 wide, as tall as the card', () => {
        for (const style of CARD_STYLES) {
            for (const form of FORMS) {
                const { svg, height } = buildCardSvg(
                    forForm(form),
                    ALL_FACTS,
                    style,
                );

                expect(svg, `${style}/${form}`).toContain(
                    `width="${CARD_WIDTH}" height="${height}" viewBox="`,
                );
                expect(height, `${style}/${form}`).toBeGreaterThan(1200);
                expect(height, `${style}/${form}`).toBeLessThan(1920);
            }
        }
    });

    it('never captions a block it has no value for, with any chip set', () => {
        for (const options of [ALL_FACTS, NO_FACTS]) {
            for (const style of CARD_STYLES) {
                for (const form of FORMS) {
                    const { svg } = buildCardSvg(forForm(form), options, style);

                    // An empty text node is what a labelled void looks like
                    // once the SVG is written out.
                    expect(svg, `${style}/${form}`).not.toContain('></text>');
                }
            }
        }
    });

    it('prints no caption on any card, even when the run has one', () => {
        const flavor = 'Seven reps, every one inside 1:41.';
        for (const style of CARD_STYLES) {
            expect(
                buildCardSvg(makeCardFacts({ flavor }), ALL_FACTS, style).svg,
                style,
            ).not.toContain('every one inside');
        }
    });

    it('knows which facts a style leaves off, so their chips can hide', () => {
        expect(printsFact(card('broadsheet'), 'badges')).toBe(true);
        expect(printsFact(card('topo'), 'hr')).toBe(true);
        expect(printsFact(card('topo'), 'elevation')).toBe(true);
        expect(printsFact(card('topo'), 'badges')).toBe(true);
        expect(printsFact(card('ticket'), 'badges')).toBe(true);
        expect(printsFact(card('splits'), 'badges')).toBe(false);
        expect(printsFact(card('splits'), 'hr')).toBe(true);
    });

    it('keys a print by its style and facts, and nothing else', () => {
        expect(printKey(card('ticket'), ALL_FACTS)).toBe('card:ticket:1:1:1:1');
        expect(printKey(card('ticket'), { ...ALL_FACTS, hr: false })).not.toBe(
            printKey(card('ticket'), ALL_FACTS),
        );
        expect(printKey(card('splits'), { ...ALL_FACTS, badges: false })).toBe(
            printKey(card('splits'), ALL_FACTS),
        );
    });
});

describe('every card at its natural height', () => {
    beforeEach(() => {
        stubBrowserTextMetrics();
        resetMeasureContext();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        resetMeasureContext();
    });

    const interval = { type: 'intervals' as const, blocks: null };
    const runs: Array<[string, CardFactsPayload]> = [
        ...FORMS.map((form): [string, CardFactsPayload] => [
            form,
            forForm(form),
        ]),
        ...(['easy', 'long', 'eight', 'pyramid', 'timed', 'many'] as const).map(
            (run): [string, CardFactsPayload] => [
                run,
                splitFacts(
                    run,
                    run === 'easy' || run === 'long'
                        ? {}
                        : { workout: interval },
                ),
            ],
        ),
        [
            'legendary intervals',
            splitFacts('eight', {
                rarity: 'legendary',
                badges: ['Heat Tamer', 'Early Bird', 'Negative Split'],
                workout: interval,
            }),
        ],
    ];

    it('is checked by a guard that does catch a drawing past the edge', () => {
        expect(
            offCard(
                '<svg viewBox="0 0 100 100"><rect x="90" y="0" width="20" height="10"/></svg>',
            ),
        ).toHaveLength(1);
        expect(
            offCard(
                '<svg viewBox="10 0 100 100"><rect x="10" y="0" width="100" height="100"/></svg>',
            ),
        ).toEqual([]);
    });

    it.each(CARD_STYLES)(
        'draws nothing past the edge of the %s export, with every chip on or off',
        (style) => {
            for (const [name, payload] of runs) {
                for (const options of [ALL_FACTS, NO_FACTS]) {
                    expect(
                        offCard(buildCardSvg(payload, options, style).svg),
                        name,
                    ).toEqual([]);
                }
            }
        },
    );

    it('grows the card with what it prints rather than squeezing it', () => {
        for (const style of ['broadsheet', 'topo'] as const) {
            expect(
                buildCardSvg(makeCardFacts(), ALL_FACTS, style).height,
                style,
            ).toBeGreaterThan(
                buildCardSvg(makeCardFacts(), NO_FACTS, style).height,
            );
        }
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

    it('lists every print of a kind in the current ink', () => {
        expect(printTargets(makeCardFacts(), 'card', 'black')).toEqual(
            CARD_STYLES.map((style) => ({ kind: 'card', style })),
        );
        expect(
            printTargets(
                makeCardFacts({ flavor: 'Held the line.' }),
                'sticker',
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

    it('offers the one-liner sticker only when the run has a caption', () => {
        const styles = (flavor: string | null) =>
            printTargets(makeCardFacts({ flavor }), 'sticker', 'white').map(
                (target) => target.style,
            );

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
                    'white',
                ).map((target) => target.style),
            ).toEqual(['stats', 'figure', 'splitbars']);
        }
        expect(
            printTargets(makeCardFacts({ polyline: null }), 'card', 'white'),
        ).toHaveLength(CARD_STYLES.length);
    });

    it('leaves the splits style of either kind out when the run has no splits, for the popup to grey out', () => {
        const off = makeCardFacts({
            splits: null,
            splits_unavailable: 'under 3 km',
        });
        const styles = (kind: 'card' | 'sticker') =>
            printTargets(off, kind, 'white').map((target) => target.style);

        expect(styles('card')).toEqual(['broadsheet', 'ticket', 'topo']);
        expect(styles('sticker')).not.toContain('splitbars');
        expect(
            printTargets(
                makeCardFacts({ splits: { mode: 'splits', segments: [] } }),
                'card',
                'white',
            ).map((target) => target.style),
        ).not.toContain('splits');
    });

    it('keys a sticker by its kind, style and ink, and not by facts it never prints', () => {
        expect(printKey(sticker, ALL_FACTS)).toBe(
            'sticker:stats:white:0:0:0:0',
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

    it('scales a wide sticker to 90% of a 1080 file inside a clear margin', () => {
        const crop = stickerCrop({ x: 300, y: 200, width: 1600, height: 1000 });

        expect(STICKER_MARGIN).toBe(54);
        expect(crop.width).toBe(CARD_WIDTH);
        expect(crop.inner).toEqual({
            x: STICKER_MARGIN,
            y: STICKER_MARGIN,
            width: 972,
            height: 608,
        });
        expect(crop.height).toBe(608 + STICKER_MARGIN * 2);
    });

    it('scales a tall sticker to the same width, so it grows taller rather than narrower', () => {
        const crop = stickerCrop({ x: 0, y: 0, width: 800, height: 1200 });

        expect(crop.width).toBe(CARD_WIDTH);
        expect(crop.inner.width).toBe(972);
        expect(crop.height).toBe(1458 + STICKER_MARGIN * 2);
    });

    it('caps a sliver of a sticker at the height of a story, narrower and centred', () => {
        const crop = stickerCrop({ x: 0, y: 0, width: 128, height: 1950 });

        expect(crop.width).toBe(CARD_WIDTH);
        expect(crop.height).toBe(1920);
        expect(crop.inner.height).toBe(1920 - STICKER_MARGIN * 2);
        expect(crop.inner.width).toBe(119);
        expect(crop.inner.x).toBe(481);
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
        resetMeasureContext();
        drawn = '';
        fontsResolved = false;

        vi.stubGlobal('fetch', () =>
            Promise.resolve({
                ok: true,
                arrayBuffer: () =>
                    Promise.resolve(new Uint8Array([1, 2, 3]).buffer),
            }),
        );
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
                setTimeout(() => {
                    this.onload?.(new Event('load'));
                }, 0);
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
            card('broadsheet'),
        );

        expect(fontsResolved).toBe(true);
        expect(print.width).toBe(CARD_WIDTH);
        expect(print.height).toBe(
            buildCardSvg(makeCardFacts(), ALL_FACTS, 'broadsheet').height,
        );
        expect(print.blob.type).toBe('image/png');
    });

    it('carries the faces inside the file, since an <img> SVG has no page fonts', async () => {
        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket'));

        expect(drawn).toContain('@font-face');
        expect(drawn).toContain("font-family:'JetBrains Mono'");
        expect(drawn).toContain('data:font/woff2;base64,');
    });

    it('embeds the one Fraunces italic face the hero figures set in', async () => {
        const fetched: string[] = [];
        vi.stubGlobal('fetch', (url: string) => {
            fetched.push(url);

            return Promise.resolve({
                ok: true,
                arrayBuffer: () =>
                    Promise.resolve(new Uint8Array([1, 2, 3]).buffer),
            });
        });

        await renderPrint(makeCardFacts(), ALL_FACTS, card('broadsheet'));

        const fraunces = fetched.filter((url) => url.includes('fraunces'));
        expect(fraunces).toHaveLength(1);
        expect(fraunces[0]).toContain('fraunces-latin-standard-italic.woff2');
    });

    it('hands back a png 1080 wide and as tall as the card for every style and form', async () => {
        for (const style of CARD_STYLES) {
            for (const form of FORMS) {
                const print = await renderPrint(
                    forForm(form),
                    ALL_FACTS,
                    card(style),
                );

                expect(
                    [print.width, print.height, print.blob.type],
                    `${style}/${form}`,
                ).toEqual([
                    CARD_WIDTH,
                    buildCardSvg(forForm(form), ALL_FACTS, style).height,
                    'image/png',
                ]);
            }
        }
    });

    it('still draws when the faces cannot be fetched', async () => {
        vi.stubGlobal('fetch', () => Promise.reject(new Error('offline')));
        resetEmbeddedFonts();

        const print = await renderPrint(
            makeCardFacts(),
            ALL_FACTS,
            card('broadsheet'),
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
                arrayBuffer: () =>
                    Promise.resolve(new Uint8Array([1, 2, 3]).buffer),
            });
        vi.stubGlobal('fetch', fetchFaces);

        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket'));
        expect(drawn).not.toContain('@font-face');

        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket'));
        await vi.waitFor(() => expect(drawn).toContain('@font-face'));
        expect(fetchFaces.mock.calls.length).toBeGreaterThan(3);
    });

    it('never embeds an error page as a face', async () => {
        vi.stubGlobal('fetch', () =>
            Promise.resolve({
                ok: false,
                status: 404,
                arrayBuffer: () =>
                    Promise.resolve(
                        new TextEncoder().encode('<html>not found</html>')
                            .buffer,
                    ),
            }),
        );

        const print = await renderPrint(
            makeCardFacts(),
            ALL_FACTS,
            card('broadsheet'),
        );

        expect(print.blob.type).toBe('image/png');
        await vi.waitFor(() => expect(drawn).not.toBe(''));
        expect(drawn).not.toContain('data:font/woff2');
    });

    it('fetches the faces once across prints after a successful fetch', async () => {
        const fetchFaces = vi.fn(() =>
            Promise.resolve({
                ok: true,
                arrayBuffer: () =>
                    Promise.resolve(new Uint8Array([1, 2, 3]).buffer),
            }),
        );
        vi.stubGlobal('fetch', fetchFaces);

        await renderPrint(makeCardFacts(), ALL_FACTS, card('ticket'));
        await renderPrint(makeCardFacts(), ALL_FACTS, card('topo'));

        expect(fetchFaces).toHaveBeenCalledTimes(3);
    });

    it('rejects when the svg will not load', async () => {
        Object.defineProperty(globalThis.Image.prototype, 'src', {
            configurable: true,
            set(this: HTMLImageElement) {
                setTimeout(() => {
                    this.onerror?.(new Event('error'));
                }, 0);
            },
        });

        await expect(
            renderPrint(makeCardFacts(), ALL_FACTS, card('topo')),
        ).rejects.toThrow('svg failed to load');
    });

    it('rejects when the canvas hands back no png', async () => {
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(
            (callback) => callback(null),
        );

        await expect(
            renderPrint(makeCardFacts(), ALL_FACTS, card('ticket')),
        ).rejects.toThrow('canvas produced no png');
    });

    it('rejects when the canvas has no 2d context', async () => {
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(
            null,
        );

        await expect(
            renderPrint(makeCardFacts(), ALL_FACTS, card('ticket')),
        ).rejects.toThrow('no 2d context');
    });

    it('crops a sticker to its content and scales it to 90% of the file width', async () => {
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

    it('prints the run caption on the one-liner sticker', async () => {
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
            ALL_FACTS,
            { kind: 'sticker', style: 'line', ink: 'white' },
        );

        await vi.waitFor(() =>
            expect(drawn).toMatch(/>Held<.*>the<.*>line\.</),
        );
    });
});

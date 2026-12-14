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
});

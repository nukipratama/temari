import { describe, expect, it } from 'vitest';

import { printFacts } from '@/lib/card/facts';
import { CITRUS, CITRUS_INK, CREAM, LEAF_DEEP } from '@/lib/card/palette';
import { renderMap } from '@/lib/card/styles/map';
import { ALL_FACTS, type CardFactsPayload } from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';

const render = (overrides: Partial<CardFactsPayload> = {}): string =>
    renderMap(printFacts(makeCardFacts(overrides), ALL_FACTS)).svg;

describe('map card', () => {
    it("draws the route over contours in the run's colour, on paper", () => {
        const svg = render();

        expect(svg).toContain(`height="1350" fill="${CREAM}"`);
        expect(svg).toMatch(
            new RegExp(`stroke="${LEAF_DEEP}" stroke-width="18"`),
        );
        expect(
            svg.match(
                new RegExp(`fill="${LEAF_DEEP}" fill-opacity="0.13"`, 'g'),
            ),
        ).toHaveLength(4);
        expect(svg).toContain('clip-path="url(#map)"');
    });

    it('darkens a citrus route so it reads on paper', () => {
        const svg = render({ effort: 'steady' });

        expect(svg).toContain(`stroke="${CITRUS_INK}"`);
        expect(svg).toContain(`fill="${CITRUS}"`);
        expect(svg).not.toContain(`stroke="${CITRUS}"`);
    });

    it('draws the same contours for the same run, others for another', () => {
        expect(render()).toBe(render());
        expect(render()).not.toBe(render({ serial: 'TMR-0419' }));
    });

    it('carries the date, the figure, its facts and the bottom line', () => {
        const svg = render();

        for (const value of [
            'temari',
            'sun 13 sep',
            '5.3',
            '142 bpm',
            'easy run · 18 m climb · 29°C',
            'senayan',
        ]) {
            expect(svg).toContain(`>${value}<`);
        }
    });
});

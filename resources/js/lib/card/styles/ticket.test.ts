import polylineCodec from '@mapbox/polyline';
import { describe, expect, it } from 'vitest';

import type { RunForm } from '@/lib/card/types';

import { MARK_ARCS } from '@/components/TemariMark';
import { printFacts } from '@/lib/card/facts';
import { CITRUS, HORIZON, INK, readableInk, SKY } from '@/lib/card/palette';
import { routeReach, TAG_CLEAR } from '@/lib/card/styles/parts';
import { barcode, renderTicket } from '@/lib/card/styles/ticket';
import {
    ALL_FACTS,
    CARD_ASPECTS,
    DEFAULT_FACTS,
    SAFE_BOTTOM,
    SAFE_TOP,
    type CardAspect,
    type CardFactsPayload,
} from '@/lib/card/types';
import { RARITY_HEX } from '@/lib/runcard';
import { makeCardFacts } from '@/test/cardFacts';

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];
const FLAVOR = 'Held the line.';

/** A route that runs the full height of whatever box it is fitted to, so its top point sits on the box top. */
const TALL_ROUTE = polylineCodec.encode([
    [0, 0],
    [0.01, 0.0001],
]);

function routeTop(svg: string, strokeWidth: number): number {
    const d =
        new RegExp(
            `<path d="([^"]+)" fill="none" stroke="[^"]+" stroke-width="${strokeWidth}"`,
        ).exec(svg)?.[1] ?? '';

    return Math.min(
        ...[...d.matchAll(/[ML][\d.]+,([\d.]+)/g)].map((m) => Number(m[1])),
    );
}

function tagBaseline(svg: string, word: string): number {
    return Number(
        new RegExp(`<text x="[\\d.]+" y="([\\d.]+)"[^>]*>[^<]*${word}<`).exec(
            svg,
        )?.[1],
    );
}

function render(
    overrides: Partial<CardFactsPayload> = {},
    aspect: CardAspect = 'story',
    options = ALL_FACTS,
): string {
    return renderTicket(printFacts(makeCardFacts(overrides), options), aspect);
}

function count(haystack: string, needle: string): number {
    return haystack.split(needle).length - 1;
}

describe('ticket', () => {
    it.each(
        FORMS.flatMap((form) => CARD_ASPECTS.map((aspect) => [form, aspect])),
    )('draws the %s form at the %s size with the lockup', (form, aspect) => {
        const svg = render(
            form === 'nogps'
                ? { form, polyline: null }
                : { form: form as RunForm },
            aspect as CardAspect,
        );
        const height = aspect === 'story' ? 1920 : 1080;

        expect(svg).toContain(`width="1080" height="${height}"`);
        expect(svg).toContain(MARK_ARCS.outer);
        expect(svg).toContain('>temari<');
        expect(svg).toMatch(/>(RUN|RECORD) PASS</);
    });

    it('sits the pass inside the story safe zone, under an ink band', () => {
        const svg = render();

        expect(svg).toContain(
            `y="${SAFE_TOP}" width="920" height="${SAFE_BOTTOM - SAFE_TOP}"`,
        );
        expect(svg).toContain(`fill="${SKY}"`);
        expect(svg).toContain('>PACE, KM BY KM<');
    });

    it('sets the hero in mono with no display face unless the flavor line is on', () => {
        expect(render()).not.toContain('Fraunces');
        expect(render({ flavor: FLAVOR })).toContain('Fraunces');
        expect(render({ flavor: FLAVOR }, 'feed')).toContain(FLAVOR);
        expect(
            render({ flavor: FLAVOR }, 'story', DEFAULT_FACTS),
        ).not.toContain(FLAVOR);
    });

    it('prints the event and the finish time on a race', () => {
        const svg = render({
            form: 'race',
            race_name: 'JAKARTA CITY 10K',
            race_distance: '10K',
        });

        expect(svg).toContain('>EVENT<');
        expect(svg).toContain('>10K<');
        expect(svg).toContain('>FINISH<');
        expect(svg).toContain('>32:18<');
    });

    it('prints a PR on a citrus record-pass band', () => {
        const svg = render({ form: 'pr' });

        expect(svg).toContain(`fill="${CITRUS}"`);
        expect(svg).toContain('>RECORD PASS<');
        expect(svg).not.toContain('>RUN PASS<');
        expect(render()).not.toContain(`fill="${CITRUS}"`);
    });

    it('cancels the route window when the run has no trace', () => {
        expect(render({ polyline: null })).toContain('>NO ROUTE · NO GPS<');
        expect(render({ polyline: null }, 'feed')).toContain('NO ROUTE');
        expect(render()).not.toContain('NO ROUTE');
    });

    it('escalates by tier: a bar, then the band in rarity colour in its place, then a border round the pass', () => {
        const bar = (height: number) => `width="920" height="${height}" fill=`;
        const band = (hex: string) => `h-920z" fill="${hex}"`;
        const border = (hex: string) =>
            `rx="42" fill="none" stroke="${hex}" stroke-width="6"`;

        expect(render({ rarity: 'common' })).not.toContain(bar(8));
        expect(render({ rarity: 'uncommon' })).toContain(bar(8));
        expect(render({ rarity: 'rare' })).toContain(bar(10));
        expect(render({ rarity: 'rare' })).toContain(band(SKY));
        expect(render({ rarity: 'epic' })).not.toContain(bar(12));
        expect(render({ rarity: 'legendary' })).not.toContain(bar(14));
        expect(render({ form: 'pr', rarity: 'epic' })).toContain(bar(12));
        expect(render({ rarity: 'epic' })).toContain(band(RARITY_HEX.epic));
        expect(render({ rarity: 'epic' })).not.toContain(
            border(RARITY_HEX.epic),
        );
        expect(render({ rarity: 'legendary' })).toContain(
            border(RARITY_HEX.legendary),
        );
    });

    it.each([
        ['rare', false],
        ['legendary', false],
        ['rare', true],
        ['legendary', true],
    ] as const)(
        'keeps the feed route clear of the %s rarity word (one-liner on: %s)',
        (rarity, flavor) => {
            const svg = render(
                {
                    rarity,
                    polyline: TALL_ROUTE,
                    flavor: flavor ? FLAVOR : null,
                },
                'feed',
            );

            expect(routeTop(svg, 7) - routeReach(7)).toBeGreaterThanOrEqual(
                tagBaseline(svg, rarity.toUpperCase()) + TAG_CLEAR,
            );
        },
    );

    it('sets the band text in whichever ink reads on its fill', () => {
        expect(render({ form: 'pr' })).toContain(
            `fill="${readableInk(CITRUS)}">RECORD PASS<`,
        );
        expect(render()).toContain(`fill="${HORIZON}">RUN PASS<`);
    });

    it('prints the weather on the stub only when the chip is on', () => {
        expect(render()).toContain('29°C');
        expect(render({}, 'feed')).toContain('29°C');
        expect(
            render({}, 'feed', { ...ALL_FACTS, weather: false }),
        ).not.toContain('29°C');
    });
});

describe('barcode', () => {
    it('draws one bar per kilometre, wider the faster, then the serial, out to forty bars', () => {
        const bars = barcode([0, 1, 0.5], 'AB', 0, 0, 400, 50, INK);

        expect(count(bars, '<rect')).toBe(40);
        expect(barcode([], 'TMR-0418', 0, 0, 400, 50, INK)).toContain(
            `fill="${INK}"`,
        );
        expect(barcode([1, 0, 1], '', 0, 0, 400, 50, INK)).not.toBe(
            barcode([0, 1, 0], '', 0, 0, 400, 50, INK),
        );
    });
});

import { describe, expect, it } from 'vitest';

import type { RunForm } from '@/lib/card/types';

import { MARK_ARCS } from '@/components/TemariMark';
import { printFacts } from '@/lib/card/facts';
import { CITRUS, HORIZON, INK, readableInk, SKY } from '@/lib/card/palette';
import { barcode, renderTicket } from '@/lib/card/styles/ticket';
import { ALL_FACTS, type CardFactsPayload } from '@/lib/card/types';
import { RARITY_HEX } from '@/lib/runcard';
import { makeCardFacts } from '@/test/cardFacts';
import { splitFacts } from '@/test/splitRuns';

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];
const INTERVALS = { type: 'intervals' as const, blocks: null };

function drawing(
    overrides: Partial<CardFactsPayload> = {},
    options = ALL_FACTS,
) {
    return renderTicket(printFacts(makeCardFacts(overrides), options));
}

function render(
    overrides: Partial<CardFactsPayload> = {},
    options = ALL_FACTS,
): string {
    return drawing(overrides, options).svg;
}

function count(haystack: string, needle: string): number {
    return haystack.split(needle).length - 1;
}

describe('ticket', () => {
    it.each(FORMS)(
        'draws the %s form cut to the pass, with the lockup',
        (form) => {
            const { svg, height } = drawing(
                form === 'nogps' ? { form, polyline: null } : { form },
            );

            expect(svg).toMatch(
                new RegExp(
                    `width="1080" height="${height}" viewBox="80 0 920 [\\d.]+"`,
                ),
            );
            expect(svg).toContain(MARK_ARCS.outer);
            expect(svg).toContain('>temari<');
            expect(svg).toMatch(/>(RUN|RECORD) PASS</);
        },
    );

    it('exports the pass alone, its notches cut through to nothing, under an ink band', () => {
        const svg = render();

        expect(svg).toContain('<mask id="pass">');
        expect(svg.match(/<circle[^>]*r="26" fill="#000"/g)).toHaveLength(2);
        expect(svg).toContain('mask="url(#pass)"');
        expect(svg).toContain(`fill="${SKY}"`);
        expect(svg).toContain('>PACE, KM BY KM<');
    });

    it('sets the hero in mono, with no display face and no caption', () => {
        const svg = render({ flavor: 'Held the line.' });

        expect(svg).not.toContain('Fraunces');
        expect(svg).not.toContain('Held the line.');
    });

    it('names a workout pass by its full label, with the short type in the class cell', () => {
        const svg = renderTicket(
            printFacts(splitFacts('eight', { workout: INTERVALS }), ALL_FACTS),
        ).svg;

        expect(svg).toContain('>INTERVALS · 6 × 800 m<');
        expect(svg).toContain('>INTERVALS<');
        expect(svg).not.toContain('>RUN PASS<');
    });

    it('keeps a race an event pass, whatever its laps showed', () => {
        const svg = render({
            form: 'race',
            race_distance: '10K',
            workout: INTERVALS,
        });

        expect(svg).toContain('>RUN PASS<');
        expect(svg).toContain('>EVENT<');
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

    it('drops a meta cell it has no value for rather than printing a bare label', () => {
        const svg = render({ date_short: '', clock: '' });

        expect(svg).not.toContain('>DATE<');
        expect(svg).not.toContain('>START<');
        expect(svg).toContain('>CLASS<');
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
        expect(render()).not.toContain('NO ROUTE');
    });

    it('escalates by tier: a bar, then the band in rarity colour in its place, then a border round the pass', () => {
        const bar = (height: number) => `width="920" height="${height}" fill=`;
        const band = (hex: string) => `h-920z" fill="${hex}"`;
        const border = (hex: string) =>
            `rx="37" fill="none" stroke="${hex}" stroke-width="6"`;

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

    it('draws the legendary border over a record pass band, not under it', () => {
        const svg = render({ form: 'pr', rarity: 'legendary' });

        expect(svg.indexOf(`stroke="${RARITY_HEX.legendary}"`)).toBeGreaterThan(
            svg.indexOf(`h-920z" fill="${CITRUS}"`),
        );
    });

    it('sets the band text in whichever ink reads on its fill', () => {
        expect(render({ form: 'pr' })).toContain(
            `fill="${readableInk(CITRUS)}">RECORD PASS<`,
        );
        expect(render()).toContain(`fill="${HORIZON}">RUN PASS<`);
    });

    it('prints the weather on the stub only when the chip is on', () => {
        expect(render()).toContain('29°C');
        expect(render({}, { ...ALL_FACTS, weather: false })).not.toContain(
            '29°C',
        );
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

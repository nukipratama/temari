import { describe, expect, it } from 'vitest';

import type { RunForm } from '@/lib/card/types';

import { MARK_ARCS } from '@/components/TemariMark';
import { printFacts } from '@/lib/card/facts';
import { CITRUS, HORIZON, INK } from '@/lib/card/palette';
import { renderTopoPlate } from '@/lib/card/styles/topo';
import { ALL_FACTS, type CardFactsPayload } from '@/lib/card/types';
import { RARITY_HEX } from '@/lib/runcard';
import { makeCardFacts } from '@/test/cardFacts';
import { lockupTop, tagBaseline, valueBaseline } from '@/test/cardGeometry';

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];

function drawing(
    overrides: Partial<CardFactsPayload> = {},
    options = ALL_FACTS,
) {
    return renderTopoPlate(printFacts(makeCardFacts(overrides), options));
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

const RING = `fill="${HORIZON}"`;

describe('topo plate', () => {
    it.each(FORMS)(
        'draws the %s form cut to the plate, with the lockup',
        (form) => {
            const { svg, height } = drawing(
                form === 'nogps' ? { form, polyline: null } : { form },
            );

            expect(svg).toContain(
                `width="1080" height="${height}" viewBox="58 -2 964 `,
            );
            expect(svg).toContain(MARK_ARCS.inner);
            expect(svg).toContain('>temari<');
        },
    );

    it('exports the plate out to its border, the relief clipped to its map', () => {
        const svg = render();

        expect(svg).toMatch(
            /x="60" y="0" width="960" height="[\d.]+" fill="#[0-9A-Fa-f]{6}" stroke="#[0-9A-Fa-f]{6}" stroke-width="4"/,
        );
        expect(render({ rarity: 'rare' })).toContain('viewBox="55 -5 970 ');
        expect(svg).toContain('clip-path="url(#relief)"');
        expect(count(svg, RING)).toBe(9);
    });

    it('prints three big figures, finish first on a race', () => {
        const easy = render();
        const race = render({
            form: 'race',
            race_name: 'JAKARTA CITY 10K',
            race_distance: '10K',
        });

        expect(easy.indexOf('>KM<')).toBeLessThan(easy.indexOf('>TIME<'));
        expect(race.indexOf('>FINISH<')).toBeLessThan(race.indexOf('>KM<'));
        expect(race).toContain('JAKARTA CITY 10K');
    });

    it('lays a flat survey grid with no relief or trace when there is none', () => {
        const svg = render({ polyline: null });

        expect(svg).toContain('>UNSURVEYED<');
        expect(count(svg, RING)).toBe(0);
        expect(svg).toContain('stroke-opacity="0.25"');
        expect(svg).not.toContain('stroke-width="24.2"');
        expect(render()).toContain('stroke-width="24.2"');
    });

    it('stamps a PR as a new best', () => {
        expect(render({ form: 'pr' })).toContain('>NEW BEST<');
        expect(render({ form: 'pr' })).toContain(`stroke="${CITRUS}"`);
        expect(render()).not.toContain('>NEW BEST<');
    });

    it('heads the plate with the workout label and prints no caption', () => {
        const svg = render({
            flavor: 'Held the line.',
            workout: { type: 'tempo', blocks: null },
        });

        expect(svg).toContain('>TEMPO<');
        expect(svg).not.toContain('Held the line.');
    });

    it('escalates by tier: border, then the relief in the rarity hue, then a certified stamp', () => {
        const border = (hex: string, width: number) =>
            `stroke="${hex}" stroke-width="${width}"`;
        const epic = render({ rarity: 'epic' });

        expect(render({ rarity: 'common' })).toContain(border(INK, 4));
        expect(render({ rarity: 'uncommon' })).toContain(
            border(RARITY_HEX.uncommon, 6),
        );
        expect(render({ rarity: 'rare' })).toContain(
            border(RARITY_HEX.rare, 10),
        );
        expect(count(render({ rarity: 'rare' }), RING)).toBe(9);
        expect(count(epic, RING)).toBe(0);
        expect(count(epic, `fill="${RARITY_HEX.epic}"`)).toBe(9);
        expect(epic).not.toContain('>CERTIFIED<');
        expect(render({ rarity: 'legendary' })).toContain('>CERTIFIED<');
    });

    it('drops a cell it has no value for from the small stat row', () => {
        const svg = render({ heart_rate: null, elevation: null });

        expect(svg).not.toContain('>AVG HR<');
        expect(svg).not.toContain('>CLIMB<');
        expect(svg).toContain('>START<');
    });

    it('prints the weather in the foot only when the chip is on', () => {
        expect(render()).toContain('29°C');
        expect(render({}, { ...ALL_FACTS, weather: false })).not.toContain(
            '29°C',
        );
    });

    it('ends the plate under its last line, shorter without badges', () => {
        expect(drawing({ badges: [] }).height).toBeLessThan(
            drawing({ badges: ['Heat Tamer'] }).height,
        );
    });

    it('keeps the lockup as clear of the stat row without badges as of the badges with them', () => {
        const bare = render({ badges: [] });
        const badged = render({ badges: ['Heat Tamer'] });

        expect(lockupTop(bare) - valueBaseline(bare, 'START')).toBeCloseTo(
            lockupTop(badged) - tagBaseline(badged, 'HEAT TAMER'),
            0,
        );
    });
});

import { describe, expect, it } from 'vitest';

import type { RunForm } from '@/lib/card/types';

import { MARK_ARCS } from '@/components/TemariMark';
import { printFacts } from '@/lib/card/facts';
import { CITRUS, HORIZON, INK } from '@/lib/card/palette';
import { TAG_CLEAR } from '@/lib/card/styles/parts';
import { renderTopoPlate } from '@/lib/card/styles/topo';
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
import { tagBaseline, voiceTop } from '@/test/cardGeometry';

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];
const FLAVOR = 'Held the line.';
const LONG_FLAVOR =
    'Hold the Line did exactly what it said it would, the last three kilometres came in faster than the first three, and the heat never got a word in edgewise today.';

function render(
    overrides: Partial<CardFactsPayload> = {},
    aspect: CardAspect = 'story',
    options = ALL_FACTS,
): string {
    return renderTopoPlate(
        printFacts(makeCardFacts(overrides), options),
        aspect,
    );
}

function count(haystack: string, needle: string): number {
    return haystack.split(needle).length - 1;
}

const RING = `fill="${HORIZON}"`;

describe('topo plate', () => {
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
        expect(svg).toContain(MARK_ARCS.inner);
        expect(svg).toContain('>temari<');
    });

    it('frames the plate inside the story safe zone, the relief clipped to its map', () => {
        const svg = render();

        expect(svg).toContain(
            `y="${SAFE_TOP}" width="960" height="${SAFE_BOTTOM - SAFE_TOP}"`,
        );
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

    it('prints the flavor line above the map only when the chip is on', () => {
        expect(render({ flavor: FLAVOR })).toContain(FLAVOR);
        expect(render({ flavor: FLAVOR }, 'feed')).toContain(FLAVOR);
        expect(
            render({ flavor: FLAVOR }, 'story', DEFAULT_FACTS),
        ).not.toContain(FLAVOR);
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

    it.each(
        (['uncommon', 'rare', 'epic', 'legendary'] as const).flatMap((rarity) =>
            CARD_ASPECTS.map((aspect) => [rarity, aspect] as const),
        ),
    )(
        'starts the voice line clear of the %s rarity word on the %s card',
        (rarity, aspect) => {
            const svg = render({ rarity, flavor: LONG_FLAVOR }, aspect);

            expect(voiceTop(svg)).toBeGreaterThanOrEqual(
                tagBaseline(svg, rarity.toUpperCase()) + TAG_CLEAR,
            );
        },
    );

    it('drops a cell it has no value for from the story row', () => {
        const svg = render({ heart_rate: null, elevation: null });

        expect(svg).not.toContain('>AVG HR<');
        expect(svg).not.toContain('>CLIMB<');
        expect(svg).toContain('>START<');
    });

    it('prints the weather in the foot only when the chip is on', () => {
        expect(render()).toContain('29°C');
        expect(
            render({}, 'story', { ...ALL_FACTS, weather: false }),
        ).not.toContain('29°C');
    });
});

import { describe, expect, it } from 'vitest';

import type { RunForm } from '@/lib/card/types';

import { MARK_ARCS } from '@/components/TemariMark';
import { printFacts } from '@/lib/card/facts';
import { HORIZON, RARITY_INK_HEX } from '@/lib/card/palette';
import { renderBroadsheet } from '@/lib/card/styles/broadsheet';
import { routeReach, TAG_CLEAR } from '@/lib/card/styles/parts';
import { ALL_FACTS, type CardFactsPayload } from '@/lib/card/types';
import { RARITY_HEX } from '@/lib/runcard';
import { makeCardFacts } from '@/test/cardFacts';
import {
    lockupTop,
    routeTop,
    tagBaseline,
    TALL_ROUTE,
    valueBaseline,
} from '@/test/cardGeometry';

const FORMS: RunForm[] = ['easy', 'long', 'race', 'pr', 'nogps'];

function drawing(
    overrides: Partial<CardFactsPayload> = {},
    options = ALL_FACTS,
) {
    return renderBroadsheet(printFacts(makeCardFacts(overrides), options));
}

function render(
    overrides: Partial<CardFactsPayload> = {},
    options = ALL_FACTS,
): string {
    return drawing(overrides, options).svg;
}

function hero(svg: string): string {
    return (
        /font-family="Fraunces" font-size="\d{3}(?:\.\d+)?"[^>]*>([^<]+)</.exec(
            svg,
        )?.[1] ?? ''
    );
}

describe('broadsheet', () => {
    it.each(FORMS)(
        'draws the %s form full bleed, as tall as the card, with the lockup',
        (form) => {
            const { svg, height } = drawing(
                form === 'nogps' ? { form, polyline: null } : { form },
            );

            expect(svg).toContain(
                `width="1080" height="${height}" viewBox="0 0 1080 ${height}"`,
            );
            expect(svg).toContain(`width="1080" height="${height}" fill=`);
            expect(svg).toContain(MARK_ARCS.outer);
            expect(svg).toContain(MARK_ARCS.inner);
            expect(svg).toContain('>temari<');
        },
    );

    it('lays the lime field over the cream foot and sets the figure across the fold', () => {
        const svg = render();

        expect(svg).toContain(`width="1080" height="840" fill="${HORIZON}"`);
        expect(hero(svg)).toBe('5.28');
        expect(svg).toContain('>KILOMETRES<');
    });

    it('makes finish time the hero on a race and heads it with the race name', () => {
        const svg = render({
            form: 'race',
            race_name: 'JAKARTA CITY 10K',
            race_distance: '10K',
        });

        expect(hero(svg)).toBe('32:18');
        expect(svg).toContain('JAKARTA CITY 10K');
        expect(svg).toContain('>DISTANCE<');
        expect(svg).not.toContain('>KILOMETRES<');
    });

    it('keeps the lime field on a PR, makes finish time the hero and stamps it a new best', () => {
        const svg = render({ form: 'pr' });

        expect(svg).toContain(`width="1080" height="840" fill="${HORIZON}"`);
        expect(hero(svg)).toBe('32:18');
        expect(svg).toContain('>DISTANCE<');
        expect(svg).toContain('>NEW BEST<');
        expect(render()).not.toContain('>NEW BEST<');
    });

    it('frames the route room as no GPS when there is no trace', () => {
        const svg = render({ form: 'long', polyline: null });

        expect(svg).toContain('>NO GPS<');
        expect(svg).toContain('stroke-dasharray="14 14"');
        expect(svg).not.toContain('stroke-width="13"');
    });

    it('heads the card with the workout label where the run kind sits', () => {
        const svg = render({
            workout: { type: 'tempo', blocks: { count: 1, minutes: 20 } },
        });

        expect(svg).toContain('>TEMPO · 20 min<');
        expect(svg).not.toContain('>EASY RUN<');
    });

    it('prints no caption, even when the run has one', () => {
        expect(render({ flavor: 'Held the line.' })).not.toContain(
            'Held the line.',
        );
        expect(render().split(MARK_ARCS.outer)).toHaveLength(2);
    });

    it('escalates by tier: the word, then a rarity route between edge bars, then a foot wash', () => {
        const edge = 'width="14" height="840"';
        const wash = 'y="840" width="1080" height=';
        const epic = render({ rarity: 'epic' });

        expect(render({ rarity: 'common' })).not.toContain('COMMON');
        expect(render({ rarity: 'uncommon' })).toContain(
            RARITY_INK_HEX.uncommon,
        );
        expect(render({ rarity: 'rare' })).not.toContain(edge);
        expect(epic.split(edge)).toHaveLength(3);
        expect(epic).toContain(`stroke="${RARITY_HEX.epic}" stroke-width="13"`);
        expect(epic).not.toContain(wash);
        expect(render({ rarity: 'legendary' })).toContain(wash);
    });

    it.each(['rare', 'epic', 'legendary'] as const)(
        'keeps the route clear of the %s rarity word',
        (rarity) => {
            const width = 13;
            const svg = render({ rarity, polyline: TALL_ROUTE });

            expect(
                routeTop(svg, width) - routeReach(width),
            ).toBeGreaterThanOrEqual(
                tagBaseline(svg, rarity.toUpperCase()) + TAG_CLEAR,
            );
        },
    );

    it('prints the badges under the stat row and the weather in the foot', () => {
        expect(render({ badges: ['Heat Tamer'] })).toContain('HEAT TAMER');
        expect(render()).toContain('29°C');
        expect(render({}, { ...ALL_FACTS, weather: false })).not.toContain(
            '29°C',
        );
    });

    it('ends the card under its last line, shorter without badges', () => {
        expect(drawing({ badges: [] }).height).toBeLessThan(
            drawing({ badges: ['Heat Tamer'] }).height,
        );
    });

    it('keeps the lockup as clear of the stat row without badges as of the badges with them', () => {
        const bare = render({ badges: [] });
        const badged = render({ badges: ['Heat Tamer'] });

        expect(lockupTop(bare) - valueBaseline(bare, 'PACE')).toBeCloseTo(
            lockupTop(badged) - tagBaseline(badged, 'HEAT TAMER'),
            0,
        );
    });

    it('drops a stat cell it cannot fill rather than ruling an empty one', () => {
        const svg = render({ heart_rate: null, elevation: null, clock: '' });

        expect(svg).toContain('>TIME<');
        expect(svg).toContain('>PACE<');
        expect(svg).not.toContain('>START<');
        expect(svg).not.toContain('>AVG HR<');
    });
});

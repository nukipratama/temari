import polylineCodec from '@mapbox/polyline';
import { describe, expect, it } from 'vitest';

import type { RunForm } from '@/lib/card/types';

import { MARK_ARCS } from '@/components/TemariMark';
import { printFacts } from '@/lib/card/facts';
import { HORIZON, RARITY_INK_HEX } from '@/lib/card/palette';
import { renderBroadsheet } from '@/lib/card/styles/broadsheet';
import { routeReach, TAG_CLEAR } from '@/lib/card/styles/parts';
import {
    ALL_FACTS,
    CARD_ASPECTS,
    DEFAULT_FACTS,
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
    return renderBroadsheet(
        printFacts(makeCardFacts(overrides), options),
        aspect,
    );
}

function hero(svg: string): string {
    return (
        /font-family="Fraunces" font-size="\d{3}(?:\.\d+)?"[^>]*>([^<]+)</.exec(
            svg,
        )?.[1] ?? ''
    );
}

describe('broadsheet', () => {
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
        expect(svg).toContain(MARK_ARCS.inner);
        expect(svg).toContain('>temari<');
    });

    it('lays the lime field over the cream foot and sets the figure across the fold', () => {
        const svg = render();

        expect(svg).toContain(`width="1080" height="1030" fill="${HORIZON}"`);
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

        expect(svg).toContain(`width="1080" height="1030" fill="${HORIZON}"`);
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

    it('prints the flavor line only when the chip is on and the sentence exists, with no mark on the lime', () => {
        const svg = render({ flavor: FLAVOR });

        expect(svg).toContain(FLAVOR);
        expect(svg.split(MARK_ARCS.outer)).toHaveLength(2);
        expect(render({ flavor: FLAVOR }, 'feed')).toContain(FLAVOR);
        expect(
            render({ flavor: FLAVOR }, 'story', DEFAULT_FACTS),
        ).not.toContain(FLAVOR);
        expect(render({ flavor: null })).not.toContain('font-size="46"');
    });

    it('starts the flavor line below the rarity word rather than under it', () => {
        const firstRow = (svg: string) =>
            Number(
                /<text x="80" y="([\d.]+)" font-family="Fraunces"/.exec(
                    svg,
                )?.[1],
            );

        expect(firstRow(render({ flavor: FLAVOR }, 'feed'))).toBeCloseTo(
            161.2,
            1,
        );
        expect(
            firstRow(render({ flavor: FLAVOR, rarity: 'rare' }, 'feed')),
        ).toBeCloseTo(191.2, 1);
    });

    it('escalates by tier: the word, then a rarity route between edge bars, then a foot wash', () => {
        const edge = 'width="14" height="1030"';
        const wash = 'y="1030" width="1080" height="890"';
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

    it.each(
        (['rare', 'epic', 'legendary'] as const).flatMap((rarity) =>
            CARD_ASPECTS.map((aspect) => [rarity, aspect] as const),
        ),
    )(
        'keeps the route clear of the %s rarity word on the %s card',
        (rarity, aspect) => {
            const width = aspect === 'story' ? 13 : 11;
            const svg = render({ rarity, polyline: TALL_ROUTE }, aspect);

            expect(
                routeTop(svg, width) - routeReach(width),
            ).toBeGreaterThanOrEqual(
                tagBaseline(svg, rarity.toUpperCase()) + TAG_CLEAR,
            );
        },
    );

    it('prints the badges on the story card and the weather in the foot', () => {
        expect(render({ badges: ['Heat Tamer'] })).toContain('HEAT TAMER');
        expect(render({}, 'feed')).toContain('29°C');
        expect(
            render({}, 'feed', { ...ALL_FACTS, weather: false }),
        ).not.toContain('29°C');
    });

    it('drops a stat cell it cannot fill rather than ruling an empty one', () => {
        const svg = render({ heart_rate: null, elevation: null, clock: '' });

        expect(svg).toContain('>TIME<');
        expect(svg).toContain('>PACE<');
        expect(svg).not.toContain('>START<');
        expect(svg).not.toContain('>AVG HR<');
    });
});

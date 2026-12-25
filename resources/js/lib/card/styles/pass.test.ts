import { describe, expect, it } from 'vitest';

import { NEUTRAL_FACE } from '@/components/temari/TemariMascot';
import { printFacts } from '@/lib/card/facts';
import { HORIZON, LEAF_DEEP, SKY } from '@/lib/card/palette';
import { renderPass } from '@/lib/card/styles/pass';
import { ALL_FACTS, type CardFactsPayload } from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';

const render = (
    overrides: Partial<CardFactsPayload> = {},
    options = ALL_FACTS,
): string => renderPass(printFacts(makeCardFacts(overrides), options)).svg;

const bars = (svg: string) =>
    [
        ...svg.matchAll(
            new RegExp(
                `<rect x="([^"]+)" y="[^"]+" width="[^"]+" height="([^"]+)" rx="[^"]+" fill="${SKY}"/>`,
                'g',
            ),
        ),
    ].map((match) => Number(match[2]));

describe('pass card', () => {
    it("cuts its corners and notches out, under a band in the run's colour", () => {
        const svg = render();

        expect(svg).toContain('mask="url(#pass)"');
        expect(svg.match(/<circle[^>]*fill="#000"/g)).toHaveLength(2);
        expect(svg).toContain(`height="170" fill="${LEAF_DEEP}"`);
        expect(render({ form: 'race' })).toContain(
            `height="170" fill="${HORIZON}"`,
        );
    });

    it('names the run on its band, and when and where on its foot', () => {
        const svg = render();

        for (const value of [
            'easy run',
            '5.3',
            'sun 13 sep, 05:41',
            'senayan',
            '18 m climb · 29°C',
        ]) {
            expect(svg).toContain(`>${value}<`);
        }
        expect(render({ clock: '' })).toContain('>sun 13 sep<');
    });

    it('moves what the run was to the foot when the band is taken', () => {
        const race = render({
            form: 'race',
            kind: 'race day',
            race_name: 'Jakarta City 10K',
            new_best: true,
        });

        expect(race).toContain('>Jakarta City 10K<');
        expect(race).toContain('>race day<');
        expect(race).toContain('>new best<');
        expect(render({ rarity: 'rare' })).toContain('>easy run<');
    });

    it('stands a bar per km, taller the faster, and none for a run under three', () => {
        const heights = bars(render({ km_paces: ['6:30', '6:00', '5:30'] }));

        expect(heights).toHaveLength(3);
        expect(heights[2]).toBeGreaterThan(heights[0]!);
        expect(bars(render({ km_paces: ['6:30', '6:00'] }))).toEqual([]);
        expect(
            bars(
                render({ km_paces: Array.from({ length: 42 }, () => '6:00') }),
            ),
        ).toHaveLength(42);
    });

    it("shows temari's face in the window of a run with no route", () => {
        expect(render({ polyline: null })).toContain(NEUTRAL_FACE.smile);
        expect(render()).not.toContain(NEUTRAL_FACE.smile);
    });

    it('leaves out an extra whose chip is off', () => {
        expect(
            render({}, { hr: false, elevation: false, weather: false }),
        ).not.toMatch(/bpm|climb|°C/);
    });
});

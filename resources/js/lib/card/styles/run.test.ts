import { describe, expect, it } from 'vitest';

import type { Effort } from '@/types/inertia';

import { NEUTRAL_FACE } from '@/components/temari/TemariMascot';
import { printFacts } from '@/lib/card/facts';
import {
    CITRUS,
    EMBER_DEEP,
    HORIZON,
    LEAF_DEEP,
    SKY_2,
} from '@/lib/card/palette';
import { renderRun } from '@/lib/card/styles/run';
import { ALL_FACTS, type CardFactsPayload } from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';

const render = (
    overrides: Partial<CardFactsPayload> = {},
    options = ALL_FACTS,
): string => renderRun(printFacts(makeCardFacts(overrides), options)).svg;

const ground = (svg: string) =>
    /<rect x="0" y="0" width="1080" height="1350" fill="([^"]+)"/.exec(
        svg,
    )?.[1];

describe('run card', () => {
    it.each<[Effort, string]>([
        ['easy', LEAF_DEEP],
        ['steady', CITRUS],
        ['hard', EMBER_DEEP],
        ['rest', SKY_2],
        ['unknown', SKY_2],
    ])('stands a run of %s effort on its colour', (effort, colour) => {
        expect(ground(render({ effort }))).toBe(colour);
        expect(ground(render({ effort, form: 'race' }))).toBe(HORIZON);
    });

    it('sets the lockup, the date, the figure, its facts and the place', () => {
        const svg = render();

        for (const value of [
            'temari',
            'sun 13 sep',
            '5.3',
            'km',
            '32:18',
            '6:07/km',
            '142 bpm',
            'easy run · 18 m climb · 29°C',
            'senayan',
        ]) {
            expect(svg).toContain(`>${value}<`);
        }
    });

    it('heads a race with its name and leads with the finish time', () => {
        const svg = render({
            form: 'race',
            kind: 'race day',
            race_name: 'Jakarta City 10K',
            new_best: true,
        });

        expect(svg).toContain('>Jakarta City 10K<');
        expect(svg).toContain('>5.3 km<');
        expect(svg).toContain('>new best<');
        expect(svg).not.toContain('sun 13 sep');
    });

    it('names a rarity without colouring the card by it', () => {
        const common = render();
        const legendary = render({ rarity: 'legendary' });
        const colours = (svg: string) =>
            new Set(svg.match(/#[0-9a-f]{6}/g) ?? []);

        expect(common).not.toContain('>common<');
        expect(legendary).toContain('>legendary<');
        expect(ground(legendary)).toBe(ground(common));
        expect(colours(legendary).size).toBe(colours(common).size + 1);
    });

    it("shows temari's face where a run has no route", () => {
        expect(render({ polyline: null })).toContain(NEUTRAL_FACE.smile);
        expect(render()).not.toContain(NEUTRAL_FACE.smile);
    });

    it('leaves out an extra whose chip is off', () => {
        const svg = render({}, { hr: false, elevation: false, weather: false });

        expect(svg).toContain('>easy run<');
        expect(svg).not.toMatch(/bpm|climb|°C/);
    });
});

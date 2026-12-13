import { describe, expect, it } from 'vitest';

import { printFacts } from '@/lib/card/facts';
import {
    badgesLine,
    drawRoute,
    frame,
    headingOf,
    heroCells,
    heroOf,
    placeLine,
    rarityTag,
    routeIn,
    statRow,
} from '@/lib/card/styles/parts';
import {
    ALL_FACTS,
    SAFE_BOTTOM,
    SAFE_TOP,
    type CardFactsPayload,
} from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';
import { defined } from '@/test/defined';

const facts = (overrides: Partial<CardFactsPayload> = {}) =>
    printFacts(makeCardFacts(overrides), ALL_FACTS);

describe('card parts', () => {
    it('holds a story inside the safe zone and insets a feed card evenly', () => {
        expect(frame('story')).toEqual({
            height: 1920,
            top: SAFE_TOP,
            bottom: SAFE_BOTTOM,
            story: true,
        });
        expect(frame('feed')).toEqual({
            height: 1080,
            top: 64,
            bottom: 1016,
            story: false,
        });
    });

    it('makes finish time the hero on a race and spends the time cell on distance', () => {
        const race = facts({ form: 'race', race_name: 'CITY 10K' });

        expect(heroOf(facts())).toEqual({ value: '5.28', km: true });
        expect(heroOf(race)).toEqual({ value: '32:18', km: false });
        expect(heroCells(facts())[0]).toEqual(['TIME', '32:18']);
        expect(heroCells(race)[0]).toEqual(['DISTANCE', '5.28 km']);
        expect(heroOf(facts(), true)).toEqual({ value: '32:18', km: false });
        expect(heroCells(facts(), true)[0]).toEqual(['DISTANCE', '5.28 km']);
        expect(headingOf(race)).toBe('CITY 10K');
        expect(headingOf(facts())).toBe('EASY RUN');
    });

    it('rules no row for no cells and prints the rarity word only from uncommon', () => {
        expect(
            statRow(
                [],
                0,
                0,
                100,
                { label: 10, value: 20 },
                { label: '#000', value: '#000' },
            ),
        ).toBe('');
        expect(rarityTag(facts(), 0, 0, 20)).toBe('');
        expect(rarityTag(facts({ rarity: 'rare' }), 0, 0, 20)).toContain(
            'RARE',
        );
    });

    it('joins place, extras and weather whole within the budget', () => {
        expect(placeLine(facts(), ['TMR-0418'], 20, 5000)).toBe(
            'SENAYAN · TMR-0418 · 29°C · WIND 8 KM/H',
        );
        expect(placeLine(facts(), ['TMR-0418'], 20, 200)).toBe('SENAYAN');
        expect(placeLine(facts(), [], 20, 400)).toBe(
            'SENAYAN · 29°C · WIND 8 KM/H',
        );
        expect(placeLine(facts(), [], 20, 400, 3)).toBe('SENAYAN');
        expect(badgesLine(facts(), 0, 0, 20, 5000, '#000')).toContain(
            'HEAT TAMER',
        );
    });

    it('fits the trace to a box and draws it with a casing and an end ring', () => {
        const route = defined(routeIn(facts(), 100, 200, 300, 300));

        expect(route.start[0]).toBeGreaterThanOrEqual(100);
        expect(routeIn(facts({ polyline: null }), 0, 0, 100, 100)).toBeNull();
        expect(drawRoute(route, '#000', 10, { casing: '#fff' })).toContain(
            'stroke="#fff" stroke-width="22"',
        );
        expect(drawRoute(route, '#000', 10)).toContain('fill="none"');
    });
});

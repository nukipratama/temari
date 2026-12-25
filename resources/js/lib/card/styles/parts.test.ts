import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { NEUTRAL_FACE } from '@/components/temari/TemariMascot';
import { printFacts } from '@/lib/card/facts';
import { CREAM, HORIZON, PRINT_TONES, SKY } from '@/lib/card/palette';
import {
    bottomRows,
    factLines,
    figure,
    header,
    heroOf,
    lowPill,
    onGround,
    ring,
    routeIn,
} from '@/lib/card/styles/parts';
import { resetMeasureContext } from '@/lib/card/svg';
import {
    ALL_FACTS,
    type CardFactsPayload,
    type CardOptions,
} from '@/lib/card/types';
import { kmArcs, ringRoute } from '@/lib/runRing';
import { makeCardFacts } from '@/test/cardFacts';
import { stubBrowserTextMetrics } from '@/test/cardMetrics';
import { defined } from '@/test/defined';

const facts = (
    overrides: Partial<CardFactsPayload> = {},
    options: CardOptions = ALL_FACTS,
) => printFacts(makeCardFacts(overrides), options);

beforeEach(() => stubBrowserTextMetrics());

afterEach(() => {
    vi.restoreAllMocks();
    resetMeasureContext();
});

describe('the figure and its facts', () => {
    it('leads with the distance, and with the finish time on a race or a record', () => {
        expect(heroOf(facts())).toEqual({ value: '5.3', unit: 'km' });
        expect(factLines(facts())).toEqual(['32:18', '6:07/km', '142 bpm']);
        for (const form of ['race', 'pr'] as const) {
            expect(heroOf(facts({ form }))).toEqual({
                value: '32:18',
                unit: null,
            });
            expect(factLines(facts({ form }))[0]).toBe('5.3 km');
        }
    });

    it('drops a fact it has no value for', () => {
        expect(factLines(facts({ pace: null, heart_rate: null }))).toEqual([
            '32:18',
        ]);
        expect(factLines(facts({}, { ...ALL_FACTS, hr: false }))).toEqual([
            '32:18',
            '6:07/km',
        ]);
    });

    it('steps a long figure down to the room it has, never past it', () => {
        const nominal = { figure: 270, unit: 67 };

        expect(
            figure('101.3', 'km', 0, 0, 300, '#000', nominal).width,
        ).toBeCloseTo(300, 5);
        expect(figure('5.3', 'km', 0, 0, 2000, '#000', nominal).svg).toContain(
            'font-size="270"',
        );
    });
});

describe('the header', () => {
    const paint = onGround(PRINT_TONES.hard);

    it('sets its label on the right, or the pill in its place', () => {
        expect(header(facts(), 'sun 13 sep', paint)).toContain('>sun 13 sep<');

        const rare = header(facts({ rarity: 'epic' }), 'sun 13 sep', paint);
        expect(rare).toContain('>epic<');
        expect(rare).toContain(`fill="${HORIZON}"`);
        expect(rare).not.toContain('sun 13 sep');
    });

    it('gives the right to a race name, and leaves its pill for the foot', () => {
        const race = facts({
            form: 'race',
            race_name: 'Jakarta City 10K',
            new_best: true,
        });
        const svg = header(race, 'sun 13 sep', paint);

        expect(svg).toContain('>Jakarta City 10K<');
        expect(svg).not.toContain('new best');
        expect(lowPill(race)).toBe('new best');
        expect(lowPill(facts({ new_best: true }))).toBeNull();
    });
});

describe('the bottom line', () => {
    it('sets what the run was, its extras and the place on one row', () => {
        expect(bottomRows(facts())).toEqual([
            {
                left: 'easy run · 18 m climb · 29°C',
                right: 'senayan',
                pill: null,
            },
        ]);
        expect(
            bottomRows(
                facts({}, { ...ALL_FACTS, elevation: false, weather: false }),
            )[0]?.left,
        ).toBe('easy run');
    });

    it('takes a second row rather than crowding or cutting the first', () => {
        const place = 'Taman Nasional Bromo Tengger Semeru Barat, Probolinggo';
        const rows = bottomRows(facts({ place }));

        expect(rows.map((row) => row.left)).toEqual([
            'easy run · 18 m climb · 29°C',
            'taman nasional bromo tengger semeru barat',
        ]);
        expect(
            bottomRows(
                facts({
                    form: 'race',
                    kind: 'race day',
                    race_name: 'City 10K',
                    new_best: true,
                    place: 'Gelora Bung Karno, Jakarta',
                }),
            ),
        ).toEqual([
            { left: 'race day', right: 'gelora bung karno', pill: 'new best' },
            { left: '18 m climb · 29°C', right: '', pill: null },
        ]);
    });

    it('says so when there is neither a place nor a route', () => {
        expect(bottomRows(facts({ place: null }))[0]?.right).toBe('');
        expect(
            bottomRows(facts({ place: null, polyline: null }))[0]?.right,
        ).toBe('no route');
    });
});

describe('the ring', () => {
    const draw = (overrides: Partial<CardFactsPayload> = {}) =>
        ring(facts(overrides), 540, 500, 600, HORIZON, CREAM);

    it("draws the run page's own arcs round its own route", () => {
        const payload = makeCardFacts();
        const svg = draw();

        for (const { d } of kmArcs(
            payload.km_paces.map((pace) => ({ pace })),
            payload.partial_km,
        )) {
            expect(svg).toContain(`d="${d}"`);
        }
        expect(svg).toContain(`d="${ringRoute(payload.polyline)}"`);
        expect(svg).not.toContain(NEUTRAL_FACE.smile);
    });

    it('closes into one ring when the run has no kms to mark, or too many', () => {
        expect(draw({ km_paces: [], partial_km: null })).toContain('<circle');
        expect(
            draw({ km_paces: Array.from({ length: 18 }, () => '6:00') }),
        ).toContain('<circle');
        expect(draw()).not.toContain('<circle');
    });

    it("puts temari's face in the ring of a run with no route", () => {
        const svg = draw({ polyline: null });

        expect(svg).toContain(NEUTRAL_FACE.smile);
        expect(svg.match(/<circle/g)).toHaveLength(2);
    });
});

describe('the route', () => {
    it('fits the trace to its box, or is null without one', () => {
        const route = defined(routeIn(facts(), 100, 200, 300, 300));

        expect(route.d).toMatch(/^M/);
        expect(route.bottom).toBeGreaterThan(200);
        expect(route.bottom).toBeLessThanOrEqual(500);
        expect(routeIn(facts({ polyline: null }), 0, 0, 100, 100)).toBeNull();
    });
});

it('paints a pill in the accent of the ground it stands on', () => {
    expect(onGround(PRINT_TONES.race)).toEqual({
        ink: SKY,
        pillFill: SKY,
        pillInk: CREAM,
    });
});

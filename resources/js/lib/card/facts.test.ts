import { describe, expect, it } from 'vitest';

import {
    hasFact,
    hasRoute,
    hasSplits,
    printFacts,
    tracePoints,
} from '@/lib/card/facts';
import { ALL_FACTS } from '@/lib/card/types';
import { makeCardFacts } from '@/test/cardFacts';
import { splitFacts } from '@/test/splitRuns';

const facts = (overrides = {}, options = ALL_FACTS) =>
    printFacts(makeCardFacts(overrides), options);

describe('print facts', () => {
    it('withholds a fact whose chip is off, and keeps the rest', () => {
        const off = facts(
            { flavor: 'Held the line.' },
            { hr: false, elevation: false, weather: false },
        );

        expect(off.heartRate).toBeNull();
        expect(off.elevation).toBeNull();
        expect(off.weather).toBeNull();
        expect(off.flavor).toBe('Held the line.');
        expect(off.km).toBe('5.3');
    });

    it("takes the run's effort as its colour, and lime for a race whatever its effort", () => {
        expect(facts({ effort: 'hard' }).tone).toBe('hard');
        expect(facts({ effort: 'unknown' }).tone).toBe('unknown');
        expect(facts({ effort: 'hard', form: 'race' }).tone).toBe('race');
    });

    it('marks a rarity from uncommon up, and a new best before any rarity', () => {
        expect(facts({ rarity: 'common' }).pill).toBeNull();
        expect(facts({ rarity: 'uncommon' }).pill).toBe('uncommon');
        expect(facts({ rarity: 'legendary' }).pill).toBe('legendary');
        expect(facts({ rarity: 'legendary', new_best: true }).pill).toBe(
            'new best',
        );
    });

    it('prints a place over its city in lowercase, and a race name as typed', () => {
        const print = facts({
            place: 'Gelora Bung Karno, Jakarta Pusat, DKI Jakarta, Indonesia',
            race_name: 'Jakarta City 10K',
        });

        expect(print.place).toBe('gelora bung karno');
        expect(print.placeLines).toEqual([
            'gelora bung karno',
            'jakarta pusat',
        ]);
        expect(facts({ place: 'Monas' }).placeLines).toEqual(['monas', null]);
        expect(print.raceName).toBe('Jakarta City 10K');
        expect(facts({ place: null }).placeLines).toBeNull();
    });
});

describe('the workout label', () => {
    const intervals = { type: 'intervals' as const, blocks: null };
    const label = (overrides = {}) => {
        const { kind, shape } = facts(overrides);

        return [kind, shape];
    };

    it('names an interval run with its reps when every rep is the same length', () => {
        expect(label(splitFacts('eight', { workout: intervals }))).toEqual([
            'intervals',
            '6 × 800 m',
        ]);
        expect(label(splitFacts('timed', { workout: intervals }))).toEqual([
            'intervals',
            '4 × 4 min',
        ]);
    });

    it('names it plainly when the reps differ or the run has no splits', () => {
        expect(label(splitFacts('pyramid', { workout: intervals }))).toEqual([
            'intervals',
            null,
        ]);
        expect(label({ workout: intervals, splits: null })).toEqual([
            'intervals',
            null,
        ]);
    });

    it.each([
        [{ count: 1, minutes: 20 }, '20 min'],
        [{ count: 2, minutes: 10 }, '2 × 10 min'],
        [null, null],
    ])(
        'names a tempo by its blocks %o when the judge measured them',
        (blocks, shape) => {
            expect(label({ workout: { type: 'tempo', blocks } })).toEqual([
                'tempo',
                shape,
            ]);
        },
    );

    it('keeps the server kind for a race and for a run that was no workout', () => {
        expect(
            label({ form: 'race', kind: 'race day', workout: intervals }),
        ).toEqual(['race day', null]);
        expect(label()).toEqual(['easy run', null]);
    });

    it('names a workout that set a record by the workout', () => {
        expect(
            label(splitFacts('eight', { form: 'pr', workout: intervals })),
        ).toEqual(['intervals', '6 × 800 m']);
    });
});

describe('fact availability', () => {
    it('answers whether the run has the fact behind each chip', () => {
        const bare = makeCardFacts({
            heart_rate: null,
            elevation: null,
            weather: null,
        });

        for (const key of ['hr', 'elevation', 'weather'] as const) {
            expect(hasFact(makeCardFacts(), key), key).toBe(true);
            expect(hasFact(bare, key), key).toBe(false);
        }
    });

    it('has splits only when there is a segment to chart', () => {
        expect(hasSplits(makeCardFacts())).toBe(true);
        expect(hasSplits(makeCardFacts({ splits: null }))).toBe(false);
        expect(
            hasSplits(
                makeCardFacts({ splits: { mode: 'splits', segments: [] } }),
            ),
        ).toBe(false);
    });
});

describe('route', () => {
    it('has a route only when the polyline draws at least two points', () => {
        expect(hasRoute(makeCardFacts())).toBe(true);
        expect(hasRoute(makeCardFacts({ polyline: null }))).toBe(false);
        expect(hasRoute(makeCardFacts({ polyline: '' }))).toBe(false);
        expect(hasRoute(makeCardFacts({ polyline: '_p~iF~ps|U' }))).toBe(false);
    });

    it('fits the run to the box, and is null when there is nothing drawable', () => {
        const points = tracePoints(makeCardFacts().polyline, 100, 100);

        expect(points).not.toBeNull();
        expect(points!.length).toBeGreaterThan(1);
        expect(tracePoints(null, 100, 100)).toBeNull();
        expect(tracePoints('', 100, 100)).toBeNull();
    });
});

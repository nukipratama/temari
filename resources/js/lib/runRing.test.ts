import { describe, expect, it } from 'vitest';

import { kmArcs, ringRoute } from '@/lib/runRing';
import { makeCardFacts } from '@/test/cardFacts';

const kms = (...paces: string[]) => paces.map((pace) => ({ pace }));

describe('kmArcs', () => {
    it('gives each km an arc, a faster one thicker', () => {
        const arcs = kmArcs(kms('6:30', '5:00'), null);

        expect(arcs.map((arc) => arc.km)).toEqual([1, 2]);
        expect(arcs[1]!.width).toBeGreaterThan(arcs[0]!.width);
        expect(new Set(arcs.map((arc) => arc.d)).size).toBe(2);
    });

    it('closes the ring with the part km the run ended on', () => {
        expect(
            kmArcs(kms('6:00', '6:00'), { distance_m: 300, pace: '6:10' }),
        ).toHaveLength(3);
        expect(kmArcs([], { distance_m: 800, pace: '5:00' })).toHaveLength(1);
    });

    it('draws no arcs past twelve kms, where they are too short to read', () => {
        const run = (count: number) =>
            kmArcs(kms(...Array.from({ length: count }, () => '6:00')), null);

        expect(run(12)).toHaveLength(12);
        expect(run(13)).toEqual([]);
        expect(run(0)).toEqual([]);
    });
});

describe('ringRoute', () => {
    it('fits the route inside the ring, centred on it', () => {
        const values = (
            ringRoute(makeCardFacts().polyline)?.match(/[\d.]+/g) ?? []
        ).map(Number);

        expect(values.length).toBeGreaterThan(3);
        expect(Math.min(...values)).toBeGreaterThanOrEqual(27);
        expect(Math.max(...values)).toBeLessThanOrEqual(73);
    });

    it('is null without a route', () => {
        expect(ringRoute(null)).toBeNull();
        expect(ringRoute('')).toBeNull();
    });
});

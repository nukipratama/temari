import polylineCodec from '@mapbox/polyline';
import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { StreamSummaryPerKm } from '@/types/inertia';

import RunRing from './RunRing';

const LOOP = polylineCodec.encode([
    [-6.21, 106.8],
    [-6.21, 106.81],
    [-6.22, 106.81],
    [-6.21, 106.8],
]);

function kms(...paces: string[]): StreamSummaryPerKm[] {
    return paces.map((pace, i) => ({ km: i + 1, pace }));
}

function renderRing(props: Partial<Parameters<typeof RunRing>[0]> = {}) {
    const { container } = render(
        <RunRing
            tone="easy"
            rows={kms('7:49', '7:51', '7:49')}
            polyline={LOOP}
            pose="chill"
            {...props}
        />,
    );

    return {
        container,
        arcs: [...container.querySelectorAll('[data-km]')],
        whole: container.querySelector('[data-ring="whole"]'),
        waiting: container.querySelector('[data-ring="waiting"]'),
        route: container.querySelector('[data-route]'),
        face: container.querySelector('[data-mascot]'),
    };
}

describe('RunRing', () => {
    it('draws one arc per km around the route', () => {
        const { arcs, whole, route, face } = renderRing();

        expect(arcs).toHaveLength(3);
        expect(whole).toBeNull();
        expect(route).not.toBeNull();
        expect(face).toBeNull();
    });

    it('draws a faster km thicker', () => {
        const { arcs } = renderRing({ rows: kms('6:30', '5:00') });
        const [slow, fast] = arcs.map((arc) =>
            Number(arc.getAttribute('stroke-width')),
        );

        expect(fast).toBeGreaterThan(Number(slow));
    });

    it('gives the last part-km its own arc', () => {
        const { arcs } = renderRing({
            partial: { distance_m: 400, pace: '7:40' },
        });

        expect(arcs).toHaveLength(4);
    });

    it('keeps a walked part-km as thick as the slowest km', () => {
        const { arcs } = renderRing({
            rows: kms('5:00', '5:30'),
            partial: { distance_m: 400, pace: '10:00' },
        });

        expect(arcs[2]?.getAttribute('stroke-width')).toBe(
            arcs[1]?.getAttribute('stroke-width'),
        );
    });

    it('still draws an arc for a run shorter than a km', () => {
        const { arcs } = renderRing({
            rows: [],
            partial: { distance_m: 800, pace: '5:00' },
        });

        expect(arcs).toHaveLength(1);
    });

    it.each([12, 13])(
        'switches to one continuous ring past 12 km (%i)',
        (n) => {
            const { arcs, whole } = renderRing({
                rows: kms(...Array.from({ length: n }, () => '6:00')),
            });

            expect(arcs).toHaveLength(n > 12 ? 0 : n);
            expect(whole === null).toBe(n <= 12);
        },
    );

    it('closes the ring for a finished run with no splits', () => {
        const { arcs, whole } = renderRing({ rows: [] });

        expect(arcs).toHaveLength(0);
        expect(whole).not.toBeNull();
    });

    it('dots the ring while the splits are still on their way', () => {
        const { whole, waiting } = renderRing({ rows: [], waiting: true });

        expect(whole).toBeNull();
        expect(waiting).toHaveAttribute('stroke-dasharray');
    });

    it("shows Temari's face where the run has no route", () => {
        const { route, face } = renderRing({ polyline: null });

        expect(route).toBeNull();
        expect(face).toHaveAttribute('data-mascot', 'chill');
    });

    it('draws dark arcs on the amber block, where lime and white fade', () => {
        const { arcs } = renderRing({ tone: 'steady' });

        expect(arcs[0]).toHaveClass('stroke-sky');
    });
});

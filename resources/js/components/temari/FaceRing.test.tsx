import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import FaceRing, { type RingPart } from './FaceRing';

function parts(ring: readonly RingPart[]) {
    const { container } = render(<FaceRing tone="rest" ring={ring} />);

    return [...container.querySelectorAll('[data-part]')];
}

function part(name: string, share: number): RingPart {
    return { name, share, color: `var(--${name})` };
}

/** Clockwise degrees from the top to where each arc starts and ends. */
function anglesOf(arc: Element): readonly [number, number] {
    const [x1, y1, x2, y2] = arc
        .getAttribute('d')!
        .match(/^M(\S+) (\S+) .* (\S+) (\S+)$/)!
        .slice(1)
        .map(Number) as [number, number, number, number];
    const angle = (x: number, y: number) =>
        ((Math.atan2(x - 50, 50 - y) * 180) / Math.PI + 360) % 360;

    return [angle(x1, y1), angle(x2, y2)];
}

describe('FaceRing', () => {
    it('draws one arc per part, in its own color', () => {
        const arcs = parts([part('a', 60), part('b', 40)]);

        expect(arcs.map((arc) => arc.getAttribute('data-part'))).toEqual([
            'a',
            'b',
        ]);
        expect(arcs[0]).toHaveAttribute('stroke', 'var(--a)');
    });

    it('sizes the arcs by share, whatever the shares add up to', () => {
        const percent = parts([part('a', 75), part('b', 25)]);
        const weight = parts([part('a', 3), part('b', 1)]);

        expect(weight.map((arc) => arc.getAttribute('d'))).toEqual(
            percent.map((arc) => arc.getAttribute('d')),
        );
    });

    it('keeps a tiny part as a dot and leaves an empty one out', () => {
        const arcs = parts([part('a', 99.6), part('b', 0.4), part('c', 0)]);

        expect(arcs).toHaveLength(2);
        expect(arcs[1]?.getAttribute('d')).not.toContain('NaN');
    });

    it('never runs an arc backwards when tiny parts squeeze one just above a dot', () => {
        const arcs = parts([
            part('a', 94.9),
            part('b', 4.3),
            part('c', 0.3),
            part('d', 0.3),
            part('e', 0.2),
        ]);

        for (const arc of arcs) {
            const [start, end] = anglesOf(arc);
            expect(end).toBeGreaterThan(start);
        }
    });

    it('nearly closes the ring for a single part', () => {
        const [arc] = parts([part('a', 100)]);
        const [start, end] = anglesOf(arc!);

        expect(start).toBeCloseTo(7.4, 0);
        expect(end).toBeCloseTo(352.6, 0);
    });

    it('is dotted with nothing to show and whole once something is done', () => {
        const dotted = render(<FaceRing tone="rest" ring="dotted" />).container;
        const whole = render(<FaceRing tone="rest" ring="whole" />).container;

        expect(dotted.querySelector('[data-ring="dotted"]')).toHaveAttribute(
            'stroke-dasharray',
        );
        expect(whole.querySelector('[data-ring="whole"]')).not.toHaveAttribute(
            'stroke-dasharray',
        );
    });

    it('is hidden from screen readers, whose numbers are printed beside it', () => {
        const { container } = render(<FaceRing tone="rest" ring="whole" />);

        expect(container.firstElementChild).toHaveAttribute(
            'aria-hidden',
            'true',
        );
    });
});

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

import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { defined } from '@/test/defined';

import RingGauge from './RingGauge';

function ring(container: HTMLElement, name: 'day' | 'week') {
    const group = defined(container.querySelector(`[data-ring="${name}"]`));

    return {
        track: defined(group.querySelector('circle')),
        fill: group.querySelector('path'),
    };
}

describe('RingGauge', () => {
    it('fills each ring by its share, past a half turn on the long arc', () => {
        const { container } = render(
            <RingGauge tone="easy" day={0.84} week={0.25} />,
        );

        expect(ring(container, 'day').fill?.getAttribute('d')).toContain(
            'A43 43 0 1 1',
        );
        expect(ring(container, 'week').fill?.getAttribute('d')).toContain(
            'A32 32 0 0 1',
        );
    });

    it('stops at a full ring when more was run than planned', () => {
        const { container } = render(
            <>
                <RingGauge tone="easy" day={1} week={0} />
                <RingGauge tone="easy" day={1.6} week={0} />
            </>,
        );

        const [full, over] = [
            ...container.querySelectorAll('[data-ring="day"] path'),
        ].map((path) => path.getAttribute('d'));
        expect(over).toBe(full);
    });

    it('dots the track with nothing to fill, and leaves it solid at zero', () => {
        const { container } = render(
            <RingGauge tone="rest" day={null} week={0} />,
        );

        const day = ring(container, 'day');
        const week = ring(container, 'week');
        expect(day.fill).toBeNull();
        expect(day.track).toHaveAttribute('stroke-dasharray');
        expect(week.fill).toBeNull();
        expect(week.track).not.toHaveAttribute('stroke-dasharray');
    });

    it('draws dark rings on the light blocks and lime on the dark ones', () => {
        const { container, rerender } = render(
            <RingGauge tone="hard" day={0.5} week={0.5} />,
        );
        expect(ring(container, 'day').fill).toHaveClass('stroke-horizon');

        rerender(<RingGauge tone="steady" day={0.5} week={0.5} />);
        expect(ring(container, 'day').fill).toHaveClass('stroke-sky');
        expect(ring(container, 'week').fill).toHaveClass('stroke-sky/70');
    });

    it("draws only the posed face, in the block's own text color, hidden from assistive tech", () => {
        const { container } = render(
            <RingGauge tone="easy" day={0} week={0} pose="sleepy" />,
        );

        const face = defined(container.querySelector('[data-mascot="sleepy"]'));
        expect(face.querySelector('[data-arc]')).toBeNull();
        expect(face.querySelector('[data-face]')).toHaveAttribute(
            'color',
            'currentColor',
        );
        expect(container.firstElementChild).toHaveAttribute(
            'aria-hidden',
            'true',
        );
    });
});

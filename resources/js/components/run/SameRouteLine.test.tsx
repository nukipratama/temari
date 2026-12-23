import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import SameRouteLine, { type SameRoute } from './SameRouteLine';

function route(overrides: Partial<SameRoute> = {}): SameRoute {
    return {
        visit: 8,
        fastest: { activity_id: 39, pace_sec_per_km: 392 },
        latest: { activity_id: 79, pace_sec_per_km: 395 },
        ...overrides,
    };
}

describe('SameRouteLine', () => {
    it('counts the visit and scopes both paces to similar runs', () => {
        const { container } = render(<SameRouteLine route={route()} />);

        expect(container).toHaveTextContent('8th time on this route');
        expect(container).toHaveTextContent(
            'similar runs: fastest 6:32/km · last 6:35/km',
        );
    });

    it('links each pace to its run', () => {
        render(<SameRouteLine route={route()} />);

        expect(
            screen.getByRole('link', { name: 'fastest 6:32/km' }),
        ).toHaveAttribute('href', '/activities/39');
        expect(
            screen.getByRole('link', { name: 'last 6:35/km' }),
        ).toHaveAttribute('href', '/activities/79');
    });

    it('names one run when the last similar run is also the fastest', () => {
        const { container } = render(
            <SameRouteLine route={route({ fastest: null })} />,
        );

        expect(screen.getAllByRole('link')).toHaveLength(1);
        expect(container).toHaveTextContent('last similar run 6:35/km');
        expect(container).not.toHaveTextContent('fastest');
    });

    it.each([
        [2, '2nd'],
        [3, '3rd'],
        [11, '11th'],
        [12, '12th'],
        [21, '21st'],
        [112, '112th'],
    ])('writes visit %i as %s', (visit, text) => {
        const { container } = render(
            <SameRouteLine route={route({ visit })} />,
        );

        expect(container).toHaveTextContent(`${text} time on this route`);
    });
});

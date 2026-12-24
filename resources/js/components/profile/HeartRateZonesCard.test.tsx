import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import HeartRateZonesCard from './HeartRateZonesCard';

describe('HeartRateZonesCard', () => {
    it('lists all five zones with their share, a tiny and an empty one too', () => {
        render(
            <HeartRateZonesCard
                zones={{ Z1: 30.2, Z2: 65.4, Z3: 4.1, Z4: 0.3, Z5: 0 }}
            />,
        );

        expect(
            screen.getAllByRole('listitem').map((row) => row.textContent),
        ).toEqual([
            'Z1 · recovery 30%',
            'Z2 · easy 65%',
            'Z3 · aerobic 4%',
            'Z4 · threshold <1%',
            'Z5 · max 0%',
        ]);
        expect(screen.getByText('last 12 weeks')).toBeInTheDocument();
    });

    it('says how zones get here when no run carried heart rate', () => {
        render(<HeartRateZonesCard zones={null} />);

        expect(
            screen.getByText(/no heart rate in your last 12 weeks/),
        ).toBeInTheDocument();
        expect(screen.queryByRole('listitem')).not.toBeInTheDocument();
    });
});

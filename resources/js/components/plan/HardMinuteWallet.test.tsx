import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import HardMinuteWallet, { HardMinuteLegend } from './HardMinuteWallet';

const UNDER = {
    cap_minutes: 60,
    spent_minutes: 29,
    booked_minutes: 15,
    left_minutes: 16,
};

const OVER = {
    cap_minutes: 60,
    spent_minutes: 66,
    booked_minutes: 0,
    left_minutes: -6,
};

describe('HardMinuteWallet', () => {
    it('leads with the minutes left, then what is used of the cap', () => {
        render(<HardMinuteWallet budget={UNDER} />);

        expect(screen.getByText('hard minutes: 16 left')).toBeInTheDocument();
        expect(screen.getByText('44 of 60')).toBeInTheDocument();
        expect(
            screen.getByRole('img', {
                name: '29 hard minutes spent, 15 booked, 16 left of a 60-minute cap',
            }),
        ).toBeInTheDocument();
    });

    it('says how far over the cap a week runs', () => {
        render(<HardMinuteWallet budget={OVER} />);

        expect(screen.getByText('hard minutes: 6 over')).toBeInTheDocument();
        expect(screen.getByText('66 of 60')).toBeInTheDocument();
    });
});

describe('HardMinuteLegend', () => {
    it('splits the minutes into run and booked under the cap', () => {
        render(<HardMinuteLegend budget={UNDER} />);

        expect(screen.getByText('29 hard min run')).toBeInTheDocument();
        expect(screen.getByText('15 booked')).toBeInTheDocument();
        expect(screen.getByText('cap 60')).toBeInTheDocument();
    });

    it('leaves booked out once nothing is', () => {
        render(<HardMinuteLegend budget={OVER} />);

        expect(screen.queryByText(/booked/)).not.toBeInTheDocument();
    });
});

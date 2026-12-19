import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { TEN_K_PACING } from '@/components/catalogue/fixtures';

import RacePacingCard from './RacePacingCard';

describe('RacePacingCard', () => {
    it('sets the pacing for a race still to run', () => {
        render(
            <RacePacingCard
                raceId={7}
                pacing={{
                    position: -1,
                    editable: true,
                    by_position: TEN_K_PACING,
                }}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'pacing' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText('how your goal time is spread over each km.'),
        ).toBeInTheDocument();
        expect(screen.getByRole('slider', { name: 'pacing' })).toHaveValue(
            '-1',
        );
    });

    it('shows the pacing fixed once the race is over', () => {
        render(
            <RacePacingCard
                raceId={7}
                pacing={{
                    position: 2,
                    editable: false,
                    by_position: TEN_K_PACING,
                }}
            />,
        );

        expect(
            screen.getByText('fixed now the race is over.'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('slider')).not.toBeInTheDocument();
        expect(screen.getByText('+1%')).toBeInTheDocument();
        expect(screen.getAllByRole('listitem')).toHaveLength(10);
    });

    it('draws no splits for a position it was not sent', () => {
        render(
            <RacePacingCard
                raceId={7}
                pacing={{ position: 2, editable: false, by_position: {} }}
            />,
        );

        expect(screen.queryAllByRole('listitem')).toHaveLength(0);
    });
});

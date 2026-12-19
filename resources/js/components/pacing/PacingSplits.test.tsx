import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { TEN_K_PACING } from '@/components/catalogue/fixtures';

import PacingSplits, { PacingHalves } from './PacingSplits';

describe('PacingSplits', () => {
    it('reads out the spread, its direction, the halves and every km', () => {
        render(
            <PacingSplits position={-6} splits={TEN_K_PACING['-6'] ?? []} />,
        );

        expect(screen.getByText('−3%')).toBeInTheDocument();
        expect(screen.getByText('start slower')).toBeInTheDocument();
        expect(screen.getByText('30:57 / 30:03')).toBeInTheDocument();
        expect(screen.getAllByRole('listitem')).toHaveLength(10);
        expect(screen.queryByRole('slider')).not.toBeInTheDocument();
    });

    it('says even with no direction at zero', () => {
        render(<PacingSplits position={0} splits={TEN_K_PACING['0'] ?? []} />);

        expect(screen.getByText('even')).toBeInTheDocument();
        expect(screen.queryByText('start slower')).not.toBeInTheDocument();
        expect(screen.getByText('30:30 / 30:30')).toBeInTheDocument();
    });

    it('shows the halves on their own', () => {
        render(<PacingHalves splits={TEN_K_PACING['6'] ?? []} />);

        expect(screen.getByText('halves')).toBeInTheDocument();
        expect(screen.getByText('30:03 / 30:57')).toBeInTheDocument();
    });
});

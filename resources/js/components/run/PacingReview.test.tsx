import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PacingReview from './PacingReview';

const splits = [
    { km: 1, distance_m: 1000, planned_sec: 368, actual_sec: 361 },
    { km: 2, distance_m: 1000, planned_sec: 367, actual_sec: 372 },
];

describe('PacingReview', () => {
    it("heads the strip with the plan's spread and direction", () => {
        render(<PacingReview review={{ position: -1, splits }} />);

        expect(
            screen.getByRole('heading', { name: 'pacing plan vs run' }),
        ).toBeInTheDocument();
        expect(screen.getByText('−0.5%')).toBeInTheDocument();
        expect(screen.getByText('start slower')).toBeInTheDocument();
        expect(
            screen.getByRole('listitem', {
                name: 'km 1: planned 6:08, ran 6:01, −7 s ahead',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('listitem', {
                name: 'km 2: planned 6:07, ran 6:12, +5 s behind',
            }),
        ).toBeInTheDocument();
    });

    it('names an even plan once, with no direction beside it', () => {
        render(<PacingReview review={{ position: 0, splits }} />);

        expect(screen.getByText('even')).toBeInTheDocument();
        expect(screen.queryByText('start slower')).not.toBeInTheDocument();
        expect(screen.queryByText('start faster')).not.toBeInTheDocument();
    });
});

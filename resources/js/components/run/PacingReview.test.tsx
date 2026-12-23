import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PacingReview from './PacingReview';

const splits = [
    { km: 1, distance_m: 1000, planned_sec: 368, actual_sec: 361 },
    { km: 2, distance_m: 1000, planned_sec: 367, actual_sec: 372 },
];

describe('PacingReview', () => {
    it("names the plan's direction and spread on the row, with each km behind it", () => {
        render(<PacingReview review={{ position: -1, splits }} />);

        fireEvent.click(
            screen.getByRole('button', {
                name: 'pacing plan vs run start slower, −0.5%',
            }),
        );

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

        expect(
            screen.getByRole('button', { name: 'pacing plan vs run even' }),
        ).toBeInTheDocument();
    });
});

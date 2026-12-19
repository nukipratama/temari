import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PacingReviewStrip from './PacingReviewStrip';

describe('PacingReviewStrip', () => {
    it('shows each km planned against run, with the seconds between coloured ahead or behind', () => {
        render(
            <PacingReviewStrip
                splits={[
                    {
                        km: 1,
                        distance_m: 1000,
                        planned_sec: 368,
                        actual_sec: 361,
                    },
                    {
                        km: 2,
                        distance_m: 1000,
                        planned_sec: 367,
                        actual_sec: 372,
                    },
                    {
                        km: 3,
                        distance_m: 1000,
                        planned_sec: 367,
                        actual_sec: 367,
                    },
                    { km: 4, distance_m: 97, planned_sec: 33, actual_sec: 31 },
                ]}
            />,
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
        expect(
            screen.getByRole('listitem', {
                name: 'km 3: planned 6:07, ran 6:07, ±0 s on plan',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('listitem', {
                name: 'km 3.1: planned 0:33, ran 0:31, −2 s ahead',
            }),
        ).toBeInTheDocument();
        expect(screen.getByText('−7 s')).toHaveClass('text-leaf-ink');
        expect(screen.getByText('+5 s')).toHaveClass('text-ember-ink');
        expect(screen.getByText('±0 s')).toHaveClass('text-text-3');
    });
});

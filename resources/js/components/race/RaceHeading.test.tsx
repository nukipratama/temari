import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import RaceHeading from './RaceHeading';

describe('RaceHeading', () => {
    it('names the race over its line and links back to the plan', () => {
        render(<RaceHeading name="Jakarta 10K" line="tomorrow" />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Jakarta 10K' }),
        ).toBeInTheDocument();
        expect(screen.getByText('tomorrow')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'plan' })).toHaveAttribute(
            'href',
            '/plan',
        );
    });

    it('keeps a title for screen readers when there is no race to name', () => {
        render(<RaceHeading />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'your race' }),
        ).toHaveClass('sr-only');
    });
});

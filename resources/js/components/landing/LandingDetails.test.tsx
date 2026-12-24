import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import LandingDetails from './LandingDetails';

describe('LandingDetails', () => {
    it('drops the data row when the server sends no copy', () => {
        render(<LandingDetails />);

        expect(
            screen.queryByRole('button', { name: /^your data/ }),
        ).not.toBeInTheDocument();
    });

    it('keeps the disclaimer in the page while its row is closed', () => {
        render(
            <LandingDetails
                trainingDisclaimer={{ headline: 'x', text: 'see a pro.' }}
            />,
        );

        expect(
            screen.getByRole('button', { name: /^your data/ }),
        ).toHaveAttribute('aria-expanded', 'false');
        expect(screen.getByText('see a pro.')).not.toBeVisible();
    });
});

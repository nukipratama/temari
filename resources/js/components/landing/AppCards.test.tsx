import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import AppCards from './AppCards';

describe('AppCards', () => {
    it("draws the app's own parts and links to none of its pages", () => {
        render(<AppCards />);

        ['splits', '17.2 km this week', 'records', '3 of 4 better'].forEach(
            (name) =>
                expect(
                    screen.getByRole('heading', { name }),
                ).toBeInTheDocument(),
        );
        expect(screen.getByText('of 32.6')).toBeInTheDocument();
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });
});

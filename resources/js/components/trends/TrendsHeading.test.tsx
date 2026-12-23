import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import TrendsHeading from './TrendsHeading';

describe('TrendsHeading', () => {
    it("asks Trends' question as its title, without repeating the tab's name", () => {
        render(<TrendsHeading />);

        expect(screen.queryByText('Trends')).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'am i getting fitter,and at what cost?',
        );
    });
});

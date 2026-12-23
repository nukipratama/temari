import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PlanHeading from './PlanHeading';

describe('PlanHeading', () => {
    it("titles the weeks ahead without repeating the tab's name", () => {
        render(<PlanHeading action={null} />);

        expect(screen.queryByText('Plan')).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'the weeks ahead.',
        );
    });

    it('sets the action beside the title', () => {
        render(<PlanHeading action={<button type="button">go</button>} />);

        expect(
            screen.getByRole('heading', { level: 1 }).parentElement,
        ).toContainElement(screen.getByRole('button', { name: 'go' }));
    });
});

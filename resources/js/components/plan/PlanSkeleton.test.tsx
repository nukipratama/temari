import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { setMockPage } from '@/test/setup';

import PlanSkeleton from './PlanSkeleton';

describe('PlanSkeleton', () => {
    it('waits on the dark hero with the week bars held under it', () => {
        const { container } = render(<PlanSkeleton />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'plan',
        );
        expect(
            container.querySelector('.page-hero > [data-tone]'),
        ).toHaveAttribute('data-tone', 'unknown');
        expect(container.querySelectorAll('.skeleton').length).toBeGreaterThan(
            2,
        );
    });

    it('appears at once rather than through the page entrance', () => {
        const { container } = render(<PlanSkeleton />);

        expect(container.firstElementChild).not.toHaveClass('reveal');
    });
});

describe('PlanSkeleton outage banner', () => {
    it('leaves the AI outage banner out, matching the Plan page', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            aiPaused: true,
        });
        render(<PlanSkeleton />);

        expect(
            screen.queryByText(/catching our breath/),
        ).not.toBeInTheDocument();
    });
});

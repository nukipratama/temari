import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { setMockPage } from '@/test/setup';

import TodaySkeleton from './TodaySkeleton';

describe('TodaySkeleton', () => {
    it('keeps the page title for screen readers', () => {
        render(<TodaySkeleton />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'today',
        );
    });

    it('holds the space of the color hero, in the dark tone until the day is known', () => {
        const { container } = render(<TodaySkeleton />);

        expect(
            container.querySelector('.page-hero > [data-tone="unknown"]'),
        ).toBeInTheDocument();
    });

    it("draws the week's seven days", () => {
        const { container } = render(<TodaySkeleton />);

        expect(
            container.querySelectorAll('.grid-cols-7 > .skeleton'),
        ).toHaveLength(7);
    });

    it('appears at once rather than through the page entrance', () => {
        const { container } = render(<TodaySkeleton />);

        expect(container.querySelector('.reveal')).toBeNull();
    });
});

describe('TodaySkeleton outage banner', () => {
    it('shows the AI outage banner while AI is paused', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            aiPaused: true,
        });
        render(<TodaySkeleton />);

        expect(screen.getByText(/catching her breath/)).toBeInTheDocument();
    });
});

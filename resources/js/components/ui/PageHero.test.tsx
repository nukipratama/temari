import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PageHero from './PageHero';

describe('PageHero', () => {
    it('renders the headline children', () => {
        render(
            <PageHero>
                Every run <em>has a story.</em>
            </PageHero>,
        );
        expect(screen.getByText('has a story.')).toBeInTheDocument();
    });

    it('sets the headline in the quote step and ink text', () => {
        render(<PageHero>Plain headline</PageHero>);
        const h1 = screen.getByText('Plain headline');
        expect(h1).toHaveClass('text-quote-lg', 'text-foreground');
    });

    it('italicizes the whole headline when requested', () => {
        render(<PageHero italic>Your heart rate zones.</PageHero>);
        expect(screen.getByText('Your heart rate zones.').className).toContain(
            'italic',
        );
    });
});

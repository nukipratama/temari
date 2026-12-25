import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';

import PairHero from './PairHero';

const block = (container: HTMLElement) =>
    container.querySelector('[data-tone]');

describe('PairHero', () => {
    it('opens on the better day: its gap, both paces and a glad face', () => {
        const { container } = render(<PairHero />);

        expect(block(container)).toHaveAttribute('data-tone', 'easy');
        expect(screen.getByText('29')).toHaveTextContent('29 sec/km faster');
        expect(screen.getByText('today 6:59/km')).toBeInTheDocument();
        expect(screen.getByText('aug 5 7:28/km')).toBeInTheDocument();
        expect(
            container.querySelector('[data-mascot="blazing"]'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'a better day' }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    it('names a worse day plainly', async () => {
        const { container } = render(<PairHero />);

        await userEvent.click(
            screen.getByRole('button', { name: 'a worse one' }),
        );

        expect(block(container)).toHaveAttribute('data-tone', 'steady');
        expect(screen.getByText('14')).toHaveTextContent('14 sec/km slower');
        expect(screen.getByText('3 bpm higher')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'a better day' }),
        ).toHaveAttribute('aria-pressed', 'false');
    });

    it('leaves the rings empty when it is too early to call', async () => {
        const { container } = render(<PairHero />);

        await userEvent.click(
            screen.getByRole('button', { name: 'too early' }),
        );

        expect(container.querySelectorAll('[data-ring] path')).toHaveLength(0);
        expect(
            screen.getByText('one match so far. not a trend yet.'),
        ).toBeInTheDocument();
    });
});

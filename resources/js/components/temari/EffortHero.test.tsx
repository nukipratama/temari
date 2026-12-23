import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { defined } from '@/test/defined';

import EffortHero from './EffortHero';

const base = { day: 0.5, week: 0.4, voice: 'keep it easy.' } as const;

describe('EffortHero', () => {
    it("paints the day's tone and prints the figure, its facts and the voice line", () => {
        const { container } = render(
            <EffortHero
                {...base}
                tone="hard"
                figure="8.0"
                facts={['interval day', 'km to run']}
            />,
        );

        const hero = defined(container.querySelector('section'));
        expect(hero).toHaveAttribute('data-tone', 'hard');
        expect(hero).toHaveClass('bg-ember-deep', 'text-cream');
        expect(screen.getByText('8.0')).toHaveClass('type-hero');
        expect(
            screen.getAllByRole('listitem').map((li) => li.textContent),
        ).toEqual(['interval day', 'km to run']);
        expect(screen.getByText('keep it easy.')).toHaveClass('type-voice');
    });

    it('keeps lime for race day, with dark text on it', () => {
        const { container } = render(
            <EffortHero {...base} tone="race" figure="56:15" />,
        );

        expect(container.querySelector('section')).toHaveClass(
            'bg-horizon',
            'text-sky',
        );
    });

    it('leaves the figure and its facts out when the day has none', () => {
        const { container } = render(<EffortHero {...base} tone="rest" />);

        expect(container.querySelector('.type-hero')).toBeNull();
        expect(screen.queryByRole('list')).not.toBeInTheDocument();
    });

    it('draws no empty list beside a figure without facts', () => {
        render(<EffortHero {...base} tone="race" figure="56:15" />);

        expect(screen.getByText('56:15')).toBeInTheDocument();
        expect(screen.queryByRole('list')).not.toBeInTheDocument();
    });

    it('links an open session as a row, toned to the block it sits on', () => {
        const row = {
            label: 'missed: tempo',
            action: 'move it',
            href: '/plan',
        };
        const { rerender } = render(
            <EffortHero {...base} tone="easy" figure="4.0" row={row} />,
        );

        const link = screen.getByRole('link', {
            name: 'missed: tempo move it',
        });
        expect(link).toHaveAttribute('href', '/plan');
        expect(link).toHaveClass('text-cream');

        rerender(<EffortHero {...base} tone="steady" figure="4.0" row={row} />);
        expect(screen.getByRole('link')).toHaveClass('text-sky');
    });

    it('leaves no gap where Temari has nothing to say', () => {
        const { container } = render(
            <EffortHero tone="easy" day={0} week={0} figure="4.0" />,
        );

        expect(container.querySelector('.type-voice')).toBeNull();
    });

    it('draws the action under the voice line', () => {
        render(
            <EffortHero
                {...base}
                tone="rest"
                action={<button type="button">sync now</button>}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'sync now' }),
        ).toBeInTheDocument();
    });

    it('stands without the ring, under its own first line, where the page asks', () => {
        const { container, rerender } = render(
            <EffortHero {...base} tone="easy" figure="5.0" />,
        );
        const withGauge = container.querySelectorAll('svg').length;

        rerender(
            <EffortHero
                tone="easy"
                figure="5.0"
                gauge={false}
                eyebrow="Sat, dec 26 · next up"
            />,
        );
        expect(withGauge).toBeGreaterThan(0);
        expect(container.querySelectorAll('svg')).toHaveLength(0);
        expect(screen.getByText('Sat, dec 26 · next up')).toBeInTheDocument();
    });
});

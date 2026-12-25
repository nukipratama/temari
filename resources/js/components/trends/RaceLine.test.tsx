import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';

import type { ActiveRace } from '@/types/inertia';

import { setMockPage } from '@/test/setup';

import RaceLine from './RaceLine';

function race(overrides: Partial<ActiveRace> = {}): ActiveRace {
    return {
        id: 1,
        race_date: '2026-05-20',
        distance_m: 10_000,
        goal_time_sec: 3120,
        name: 'Bandung 10K',
        ...overrides,
    };
}

describe('RaceLine', () => {
    beforeEach(() => {
        setMockPage({ today: '2026-05-10' });
    });

    it.each([
        ['2026-05-20', 'Bandung 10K in 10 days'],
        ['2026-05-11', 'Bandung 10K is tomorrow'],
        ['2026-05-10', 'Bandung 10K is today'],
        ['2026-05-09', 'Bandung 10K is over'],
    ])('says how far off a race on %s is, in one link', (race_date, line) => {
        render(<RaceLine race={race({ race_date })} />);

        expect(screen.getByRole('link', { name: line })).toHaveAttribute(
            'href',
            '/race',
        );
    });

    it('names an untitled race, and offers to set one when there is none', () => {
        const { rerender } = render(<RaceLine race={race({ name: null })} />);
        expect(
            screen.getByRole('link', { name: 'your race in 10 days' }),
        ).toBeInTheDocument();

        rerender(<RaceLine race={null} />);
        expect(
            screen.getByRole('link', { name: 'set a race' }),
        ).toHaveAttribute('href', '/race');
    });
});

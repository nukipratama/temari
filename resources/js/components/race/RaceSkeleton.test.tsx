import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import Race from '@/pages/Race';
import { setMockDeferred, setMockPage } from '@/test/setup';

import RaceSkeleton from './RaceSkeleton';

const ACTIVE_RACE = {
    id: 1,
    race_date: '2026-12-06',
    distance_m: 10_000,
    goal_time_sec: 3_000,
    name: 'Jakarta 10K',
};

describe('RaceSkeleton', () => {
    it('titles the page and links back to the plan before a race is known', () => {
        render(<RaceSkeleton />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'your race' }),
        ).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'plan' })).toHaveAttribute(
            'href',
            '/plan',
        );
    });

    it('names the race and its day, in the color of race day when it is today', () => {
        setMockPage({ activeRace: ACTIVE_RACE, today: '2026-11-26' });
        const { container, unmount } = render(<RaceSkeleton />);

        expect(screen.getByText('Jakarta 10K')).toBeInTheDocument();
        expect(
            screen.getByText('sunday, dec 06 · 10 days'),
        ).toBeInTheDocument();
        expect(container.querySelector('[data-tone="rest"]')).not.toBeNull();
        unmount();

        setMockPage({ activeRace: ACTIVE_RACE, today: '2026-12-06' });
        const raceDay = render(<RaceSkeleton />).container;
        expect(raceDay.querySelector('[data-tone="race"]')).not.toBeNull();
    });

    it('lays out exactly what the race shows while its props are deferred', () => {
        setMockPage({ activeRace: ACTIVE_RACE, today: '2026-11-26' });
        setMockDeferred(['race', 'projection', 'past_races']);
        const page = render(<Race has_race />).container;
        const skeleton = render(<RaceSkeleton />).container;

        expect(page.innerHTML).toBe(skeleton.innerHTML);
    });

    it('appears at once rather than through the page entrance', () => {
        const { container } = render(<RaceSkeleton />);

        expect(container.querySelector('.reveal')).toBeNull();
    });
});

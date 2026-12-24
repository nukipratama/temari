import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { weeklySnapshot } from '@/components/catalogue/fixtures';
import { run } from '@/pages/Activities/runFixture';
import { groupByWeek } from '@/pages/Activities/weekBuckets';
import { defined } from '@/test/defined';
import { setMockPage } from '@/test/setup';

import WeekHero from './WeekHero';

const WEEK = defined(
    groupByWeek([run(1, 'Morning', '2026-05-19T06:00:00')])[0],
);

describe('WeekHero', () => {
    it('names the running week and counts its runs', () => {
        setMockPage({ today: '2026-05-21' });
        render(<WeekHero bucket={WEEK} snapshot={null} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'this week' }),
        ).toBeInTheDocument();
        expect(screen.getByText('5.0')).toHaveTextContent('5.0 km');
        expect(
            screen.getAllByRole('listitem').map((li) => li.textContent),
        ).toEqual(['1 run']);
    });

    it('names an older week by its dates and reads its closed totals', () => {
        setMockPage({ today: '2026-06-21' });
        render(
            <WeekHero
                bucket={WEEK}
                snapshot={weeklySnapshot({
                    is_current_week: false,
                    runs: 4,
                    distance_km: 35.5,
                    form_status: 'overreaching',
                })}
            />,
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            WEEK.label,
        );
        expect(screen.getByText('35.5')).toBeInTheDocument();
        expect(
            screen.getAllByRole('listitem').map((li) => li.textContent),
        ).toEqual(['4 runs', 'load heavy']);
    });
});

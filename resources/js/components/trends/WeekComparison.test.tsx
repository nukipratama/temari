import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { WeekComparison as Payload } from '@/types/inertia';

import WeekComparison from './WeekComparison';

function payload(overrides: Partial<Payload> = {}): Payload {
    return {
        this_week_km: 18.4,
        last_week_km: 22.1,
        this_week_runs: 3,
        last_week_runs: 4,
        date_ranges: {
            this_week: { end: '2026-05-14' },
            load: { start: '2026-05-08', end: '2026-05-14' },
        },
        ...overrides,
    };
}

function lines(): (string | null)[] {
    return screen.getAllByRole('listitem').map((line) => line.textContent);
}

describe('WeekComparison', () => {
    it('sets km beside the figure, not in a label', () => {
        render(<WeekComparison weekComparison={payload()} />);

        expect(
            screen.getByRole('heading', { level: 2, name: 'this week so far' }),
        ).toBeInTheDocument();
        expect(screen.getByText('18.4')).toHaveTextContent('18.4 km');
        expect(screen.getByText('km')).toHaveClass('type-title');
    });

    it('compares km and runs with last week through the same weekday', () => {
        render(<WeekComparison weekComparison={payload()} />);

        expect(lines()).toEqual([
            '−3.7 km on last week by thu',
            '3 runs, 1 fewer',
        ]);
    });

    it.each([
        [1, 1, '1 run, the same'],
        [5, 3, '5 runs, 2 more'],
        [2, null, '2 runs'],
    ])('counts %s runs against %s as "%s"', (runs, lastRuns, line) => {
        render(
            <WeekComparison
                weekComparison={payload({
                    this_week_runs: runs,
                    last_week_runs: lastRuns,
                })}
            />,
        );

        expect(lines()).toContain(line);
    });

    it.each([
        [32.4, 4, 'last week: 32.4 km in 4 runs by thu.'],
        [5, 1, 'last week: 5.0 km in 1 run by thu.'],
    ])(
        'says there are no runs yet, beside last week at %s km in %s',
        (lastKm, lastRuns, line) => {
            render(
                <WeekComparison
                    weekComparison={payload({
                        this_week_km: null,
                        last_week_km: lastKm,
                        this_week_runs: null,
                        last_week_runs: lastRuns,
                    })}
                />,
            );

            expect(screen.getByText('no runs yet.')).toBeInTheDocument();
            expect(screen.getByText(line)).toBeInTheDocument();
            expect(screen.queryAllByRole('listitem')).toHaveLength(0);
        },
    );

    it.each([
        [null, null],
        [0, 0],
    ])(
        'leaves last week out when it had nothing (%s km)',
        (lastKm, lastRuns) => {
            render(
                <WeekComparison
                    weekComparison={payload({
                        this_week_km: null,
                        last_week_km: lastKm,
                        this_week_runs: null,
                        last_week_runs: lastRuns,
                    })}
                />,
            );

            expect(screen.getByText('no runs yet.')).toBeInTheDocument();
            expect(screen.queryByText(/last week/)).not.toBeInTheDocument();
        },
    );
});

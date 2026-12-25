import { render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';

import type { WeekPlan, WeekPlanDay } from '@/types/inertia';

import { setMockPage } from '@/test/setup';
import {
    makeDay as day,
    makeWeekPlan,
    TODAY,
    WEEK_DATES as MON_TO_SUN,
    weekSnapshot,
} from '@/test/weekPlan';

import WeekPlanWidget from './WeekPlanWidget';

const snapshot = { ...weekSnapshot, distance_km: 18.2 };

beforeEach(() => {
    setMockPage({ today: TODAY });
});

function weekOf(
    days: WeekPlanDay[],
    overrides: Partial<WeekPlan> = {},
): WeekPlan {
    return makeWeekPlan({}, { days, ...overrides });
}

describe('WeekPlanWidget', () => {
    it('says why the week is this size only in a week when something changed', () => {
        const line = 'a recovery week, lighter on purpose.';
        const { rerender } = render(
            <WeekPlanWidget weekPlan={weekOf([])} snapshot={snapshot} />,
        );
        expect(
            screen.queryByRole('button', { name: line }),
        ).not.toBeInTheDocument();

        rerender(
            <WeekPlanWidget
                weekPlan={weekOf([])}
                snapshot={snapshot}
                weekSize={{ line, facts: [] }}
            />,
        );
        expect(screen.getByRole('button', { name: line })).toBeInTheDocument();
    });

    it('leads with the km run against the km planned, and the phase', async () => {
        render(
            <WeekPlanWidget weekPlan={makeWeekPlan()} snapshot={snapshot} />,
        );

        await waitFor(() => {
            expect(
                screen.getByRole('heading', { name: '18.2 km this week' }),
            ).toBeInTheDocument();
        });
        expect(screen.getByText('of 32.0 · build')).toBeInTheDocument();
        expect(screen.queryByText(/sessions|trimp/)).not.toBeInTheDocument();
        expect(screen.queryByText('eased')).not.toBeInTheDocument();
    });

    it('calls a general-zone week what Plan calls it', () => {
        render(
            <WeekPlanWidget
                weekPlan={weekOf([], { zone: 'general' })}
                snapshot={snapshot}
            />,
        );

        expect(screen.getByText('of 32.0 · maintain')).toBeInTheDocument();
    });

    it('states a week with nothing run yet as a plain zero', () => {
        render(<WeekPlanWidget weekPlan={makeWeekPlan()} snapshot={null} />);

        expect(
            screen.getByRole('heading', { name: '0 km this week' }),
        ).toBeInTheDocument();
    });

    it('names the original total beside an eased week', () => {
        render(
            <WeekPlanWidget
                weekPlan={makeWeekPlan(
                    {},
                    { planned_km_this_week: 24.6, planned_km_eased_from: 26.9 },
                )}
                snapshot={snapshot}
            />,
        );

        expect(screen.getByText('of 24.6 · build')).toBeInTheDocument();
        expect(screen.getByText('26.9')).toBeInTheDocument();
        expect(screen.getByText('eased')).toBeInTheDocument();
    });

    it('tells overreached apart from a plain done day in its name', () => {
        const days = MON_TO_SUN.map((date, i) =>
            day({
                date,
                status: i === 0 ? 'overreached' : 'done',
                compliance_score: i === 0 ? 154 : 100,
            }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(
            screen.getByRole('link', { name: /^mon · overreached/ }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: /^tue · done/ }),
        ).toBeInTheDocument();
    });

    it('names a day skipped before it passed as skipped, not upcoming', () => {
        const days = MON_TO_SUN.map((date) =>
            day({ date, skipped: date === TODAY }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(
            screen.getByRole('link', { name: /^wed · skipped/ }),
        ).toBeInTheDocument();
    });

    it("shows a run-anyway rest day's actual distance, the way the prototype's wednesday cell does", () => {
        const days = MON_TO_SUN.map((date) =>
            date === '2026-01-06'
                ? day({
                      date,
                      session_type: 'rest',
                      status: 'done',
                      ran_anyway: true,
                      actual_km: 4.2,
                  })
                : day({ date }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(screen.getByText('4.2')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: /^tue · done/ }),
        ).toBeInTheDocument();
    });

    it("exposes each day's status and compliance score as an accessible title", () => {
        const days = MON_TO_SUN.map((date) =>
            date === '2026-01-05'
                ? day({ date, status: 'partial', compliance_score: 62 })
                : day({ date }),
        );
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(
            container.querySelector(
                'li[title="partial · planned 8.0 km · 62%"]',
            ),
        ).toBeInTheDocument();
    });

    it('reads an elapsed day as what was run and a day still ahead as what is planned', () => {
        const days = MON_TO_SUN.map((date) =>
            date === '2026-01-05'
                ? day({ date, status: 'done', actual_km: 9.4 })
                : day({ date }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(screen.getByText('9.4')).toBeInTheDocument();
        expect(screen.getAllByText('8.0')).toHaveLength(5);
        expect(
            screen.getByRole('link', { name: /^mon · done · .*ran 9\.4 km/ }),
        ).toBeInTheDocument();
    });

    it('calls a kept rest day rest, as the plan page does', () => {
        const days = MON_TO_SUN.map((date) =>
            date === '2026-01-05'
                ? day({ date, session_type: 'rest', status: 'done' })
                : day({ date }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(
            screen.getByRole('link', { name: /^mon · rest/ }),
        ).toBeInTheDocument();
    });

    it('leaves a run rest day showing the actual alone', () => {
        const days = MON_TO_SUN.map((date) =>
            date === '2026-01-05'
                ? day({
                      date,
                      session_type: 'rest',
                      status: 'done',
                      ran_anyway: true,
                      actual_km: 4.2,
                  })
                : day({ date }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(screen.getByText('4.2')).toBeInTheDocument();
    });

    it('states every day distance to one decimal, never a bare integer with a k', () => {
        const days = MON_TO_SUN.map((date) =>
            date === '2026-01-05'
                ? day({
                      date,
                      status: 'done',
                      distance_km: 9.14,
                      actual_km: 5,
                  })
                : day({ date }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(screen.getByText('5.0')).toBeInTheDocument();
        expect(screen.queryByText('5k')).not.toBeInTheDocument();
    });

    it('names the same planned km the bar shows when the ask differs from the plan', () => {
        const days = MON_TO_SUN.map((date) =>
            date === TODAY
                ? day({ date, distance_km: 9, prescribed_km: 6 })
                : day({ date }),
        );
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(
            screen.getByRole('link', { name: /^wed · .*planned 6\.0 km/ }),
        ).toHaveTextContent('6.0');
    });

    it('links each day into the plan at that day', () => {
        const days = MON_TO_SUN.map((date) => day({ date }));
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(screen.getByRole('link', { name: /^mon ·/ })).toHaveAttribute(
            'href',
            '/plan?day=2026-01-05',
        );
        expect(screen.getByRole('link', { name: /^sun ·/ })).toHaveAttribute(
            'href',
            '/plan?day=2026-01-11',
        );
    });

    it("colors each day's bar by its session-type effort", () => {
        const days = MON_TO_SUN.map((date, i) =>
            day({
                date,
                actual_km: i < 2 ? 8 : null,
                session_type:
                    ['tempo', 'easy', 'rest', 'long'][i % 4] ?? 'easy',
            }),
        );
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        const fills = [
            ...container.querySelectorAll(
                'li [data-bar="day"], li [data-bar="rest"]',
            ),
        ].map((bar) => bar.firstElementChild?.className ?? bar.className);
        expect(fills[0]).toContain('bg-citrus');
        expect(fills[1]).toContain('bg-leaf');
        expect(fills[2]).toContain('bg-border');
        expect(fills[3]).toContain('bg-citrus');
    });

    it('renders one cell per day and rings today', () => {
        const days = MON_TO_SUN.map((date) => day({ date }));
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(
            screen.getAllByText(/^(mon|tue|wed|thu|fri|sat|sun)$/),
        ).toHaveLength(7);
        expect(container.querySelectorAll('li a.ring-inset')).toHaveLength(1);
    });
});

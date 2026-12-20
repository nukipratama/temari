import { render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';

import type { WeekPlan, WeekPlanDay, WeeklySnapshot } from '@/types/inertia';

import { setMockPage } from '@/test/setup';

import WeekPlanWidget from './WeekPlanWidget';

const snapshot: WeeklySnapshot = {
    id: 1,
    user_id: 1,
    week_ending: '2026-01-11',
    runs: 3,
    distance_km: 18.2,
    weekly_trimp: 214,
    ctl_42d: 42,
    atl_7d: 44.5,
    form: -2.5,
    form_status: 'optimal',
    avg_decoupling: 3.2,
    avg_decoupling_v2: 3.2,
    monotony: 1.4,
    strain: 392,
};

beforeEach(() => {
    setMockPage({ today: '2026-01-07' });
});

function day(overrides: Partial<WeekPlanDay>): WeekPlanDay {
    return {
        id: 1,
        date: '2026-01-05',
        phase: 'build',
        session_type: 'easy',
        segments: [
            {
                key: 'main',
                minutes: 48,
                zone: 'Z2',
                pace_label: 'easy',
                km: 5.2,
                pace_sec_per_km: 360,
            },
        ],
        distance_km: 8,
        asked_km: 8,
        pinned: false,
        skipped: false,
        status: 'planned',
        compliance_score: null,
        ran_anyway: false,
        prescribed_km: null,
        prescription_why: null,
        budget_change: null,
        fall_off_tilt: null,
        goal_pace: null,
        stepping_stone: false,
        closes_at_goal_pace: false,
        fast_finish: null,
        race_long: null,
        time_trial: null,
        pacing: null,
        purpose: null,
        hr_cap_bpm: null,
        advice_note: null,
        eased_from: null,
        pace_eased_from: null,
        dropped_from: null,
        hard_day_why: null,
        credit_note: null,
        ran_hot: false,
        result_note: null,
        ran_pace_sec_per_km: null,
        ran_label: null,
        actual_km: null,
        credited_km: null,
        activities: [],
        override: null,
        ...overrides,
    };
}

function weekOf(
    days: WeekPlanDay[],
    overrides: Partial<WeekPlan> = {},
): WeekPlan {
    return {
        sessions_this_week: 5,
        phase: 'build',
        planned_km_this_week: 32,
        planned_km_eased_from: null,
        credited_this_week: 2,
        extra_this_week: 0,
        hard_budget: null,
        hard_bookings: [],
        days,
        ...overrides,
    };
}

const MON_TO_SUN = [
    '2026-01-05',
    '2026-01-06',
    '2026-01-07',
    '2026-01-08',
    '2026-01-09',
    '2026-01-10',
    '2026-01-11',
];

function expectWeekKm(actual: string, planned: string) {
    expect(
        screen.getByText(actual, { selector: '.text-stat' }),
    ).toBeInTheDocument();
    expect(screen.getByText(`/ ${planned} km`)).toBeInTheDocument();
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

    it("reads the week's sessions, actual against planned km, trimp and phase", async () => {
        const days = MON_TO_SUN.map((date) => day({ date, id: date.length }));
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        await waitFor(() => {
            expect(screen.getByText('2/5')).toBeInTheDocument();
            expectWeekKm('18.2', '32.0');
            expect(screen.getByText('214')).toBeInTheDocument();
        });
        expect(screen.getByText('sessions')).toBeInTheDocument();
        expect(screen.getByText('trimp')).toBeInTheDocument();
        expect(screen.getByText('build')).toBeInTheDocument();
    });

    it('notes rest-day runs beside the sessions figure only in a week that has them', async () => {
        const days = MON_TO_SUN.map((date) => day({ date, id: date.length }));
        const { rerender } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );
        await waitFor(() => {
            expect(screen.getByText('2/5')).toBeInTheDocument();
        });
        expect(screen.queryByText(/extra$/)).not.toBeInTheDocument();

        rerender(
            <WeekPlanWidget
                weekPlan={weekOf(days, { extra_this_week: 1 })}
                snapshot={snapshot}
            />,
        );
        expect(screen.getByText('+1 extra')).toBeInTheDocument();
    });

    it('totals an eased week at the eased km and names the original beside it', async () => {
        const days = MON_TO_SUN.map((date) => day({ date, id: date.length }));
        render(
            <WeekPlanWidget
                weekPlan={weekOf(days, {
                    planned_km_this_week: 24.6,
                    planned_km_eased_from: 26.9,
                })}
                snapshot={snapshot}
            />,
        );

        await waitFor(() => {
            expectWeekKm('18.2', '24.6');
        });
        expect(
            screen.getByText('km', { selector: '.text-text-3' }),
        ).toBeInTheDocument();
        expect(screen.getByText('26.9')).toBeInTheDocument();
        expect(screen.getByText('24.6')).toBeInTheDocument();
        expect(screen.getByText('eased')).toBeInTheDocument();
    });

    it('names no original on a week nothing eased', async () => {
        const days = MON_TO_SUN.map((date) => day({ date, id: date.length }));
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        await waitFor(() => {
            expectWeekKm('18.2', '32.0');
        });
        expect(screen.queryByText(/eased from/)).not.toBeInTheDocument();
    });

    it('states a week with nothing run yet as a plain zero, not 0.0', async () => {
        const days = MON_TO_SUN.map((date) => day({ date, id: date.length }));
        render(
            <WeekPlanWidget
                weekPlan={weekOf(days)}
                snapshot={{ ...snapshot, distance_km: 0, weekly_trimp: null }}
            />,
        );

        await waitFor(() => {
            expectWeekKm('0', '32.0');
        });
        expect(screen.getByText('—')).toBeInTheDocument();
    });

    it('falls back to dashes when no snapshot has been written for the week', async () => {
        const days = MON_TO_SUN.map((date) => day({ date, id: date.length }));
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={null} />);

        await waitFor(() => {
            expectWeekKm('0', '32.0');
        });
        expect(screen.getByText('—')).toBeInTheDocument();
    });

    it('renders a day glyph icon by session type, not by status', () => {
        const days = MON_TO_SUN.map((date, i) =>
            day({
                date,
                session_type:
                    ['tempo', 'easy', 'long', 'rest'][i % 4] ?? 'easy',
            }),
        );
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(
            container.querySelector('[data-icon="Flame"]'),
        ).toBeInTheDocument();
        expect(
            container.querySelector('[data-icon="Feather"]'),
        ).toBeInTheDocument();
        expect(
            container.querySelector('[data-icon="Bed"]'),
        ).toBeInTheDocument();
    });

    it('tells overreached apart from a plain done day by glyph, never by color', () => {
        const days = MON_TO_SUN.map((date, i) =>
            day({
                date,
                status: i === 0 ? 'overreached' : 'done',
                compliance_score: i === 0 ? 154 : 100,
            }),
        );
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(
            container.querySelector(
                '[title^="overreached"] [data-icon="ArrowUp"]',
            ),
        ).toBeInTheDocument();
        expect(
            container.querySelector('[title^="done"] [data-icon="Check"]'),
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
                      prescribed_km: null,
                      prescription_why: null,
                      budget_change: null,
                      fall_off_tilt: null,
                      goal_pace: null,
                      stepping_stone: false,
                      closes_at_goal_pace: false,
                      fast_finish: null,
                      race_long: null,
                      time_trial: null,
                      pacing: null,
                      purpose: null,
                      hr_cap_bpm: null,
                      actual_km: 4.2,
                  })
                : day({ date }),
        );
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(screen.getByText('4.2')).toBeInTheDocument();
        expect(
            container.querySelector('[title^="done"] [data-icon="Check"]'),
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
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(screen.getByText('9.4')).toBeInTheDocument();
        expect(screen.getByText('of 8.0')).toBeInTheDocument();
        expect(screen.getAllByText('8.0')).toHaveLength(6);
        expect(
            screen.getByRole('link', { name: /ran 9\.4 km/ }),
        ).toBeInTheDocument();
        expect(
            container.querySelector('[title^="done"] [data-icon="Check"]'),
        ).toBeInTheDocument();
    });

    it('leaves a run rest day showing the actual alone, with nothing to be "of"', () => {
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
        expect(screen.queryByText(/^of /)).not.toBeInTheDocument();
    });

    it('links out to the full plan, which states today once, on the today card', () => {
        const days = MON_TO_SUN.map((date) => day({ date }));
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(
            screen.getByRole('link', { name: 'see the plan' }),
        ).toHaveAttribute('href', '/plan');
        expect(screen.queryByText(/today ·/)).not.toBeInTheDocument();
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
        expect(screen.getByText('of 9.1')).toBeInTheDocument();
        expect(screen.queryByText('5k')).not.toBeInTheDocument();
        expect(screen.queryByText('of 9.1k')).not.toBeInTheDocument();
    });

    it('links each day into the plan at that day', () => {
        const days = MON_TO_SUN.map((date) => day({ date }));
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        expect(screen.getByRole('link', { name: /^Mon ·/ })).toHaveAttribute(
            'href',
            '/plan?day=2026-01-05',
        );
        expect(screen.getByRole('link', { name: /^Sun ·/ })).toHaveAttribute(
            'href',
            '/plan?day=2026-01-11',
        );
    });

    it('leads with the week km as the hero number and tiles sessions beside trimp', async () => {
        const days = MON_TO_SUN.map((date) => day({ date }));
        render(<WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />);

        await waitFor(() => {
            expectWeekKm('18.2', '32.0');
        });
        const tiles = screen.getByText('sessions').closest('.grid-cols-2');
        expect(tiles).toHaveClass('grid-cols-2');
        expect(tiles?.children).toHaveLength(2);
        expect(tiles?.contains(screen.getByText('trimp'))).toBe(true);
    });

    it("colors each day cell's edge by its session-type effort", () => {
        const days = MON_TO_SUN.map((date, i) =>
            day({
                date,
                session_type:
                    ['tempo', 'easy', 'rest', 'long'][i % 4] ?? 'easy',
            }),
        );
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(container.querySelector('.border-citrus')).not.toBeNull();
        expect(container.querySelector('.border-leaf')).not.toBeNull();
        expect(
            container.querySelector('.border-dashed.border-border'),
        ).not.toBeNull();
    });

    it('renders one cell per day and rings today', () => {
        const days = MON_TO_SUN.map((date) => day({ date }));
        const { container } = render(
            <WeekPlanWidget weekPlan={weekOf(days)} snapshot={snapshot} />,
        );

        expect(
            screen.getAllByText(/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)$/),
        ).toHaveLength(7);
        expect(container.querySelectorAll('li a.ring-inset')).toHaveLength(1);
    });
});

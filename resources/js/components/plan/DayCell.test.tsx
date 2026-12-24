import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { PlanDay } from '@/lib/plan';

import { defined } from '@/test/defined';

import { DayCellBody, weekBarScaleKm } from './DayCell';

function day(overrides: Partial<PlanDay> = {}): PlanDay {
    return {
        id: 1,
        date: '2026-06-15',
        phase: 'base',
        session_type: 'easy',
        segments: [],
        distance_km: 6,
        asked_km: 6,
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

function bars(container: HTMLElement) {
    return {
        day: container.querySelector<HTMLElement>('[data-bar="day"]'),
        ran: container.querySelector<HTMLElement>('[data-bar="ran"]'),
        missed: container.querySelector<HTMLElement>('[data-bar="missed"]'),
        rest: container.querySelector<HTMLElement>('[data-bar="rest"]'),
    };
}

describe('weekBarScaleKm', () => {
    it("is the week's longest day, planned or run, ignoring what a rest day would ask", () => {
        expect(
            weekBarScaleKm([
                day({ distance_km: 6 }),
                day({ distance_km: 5, actual_km: 12.4 }),
                day({ session_type: 'rest', distance_km: 20 }),
            ]),
        ).toBe(12.4);
        expect(weekBarScaleKm([])).toBe(0);
    });
});

describe('DayCellBody', () => {
    const YESTERDAY = '2026-06-14';
    const TODAY = '2026-06-15';
    const TOMORROW = '2026-06-16';

    function renderBody(overrides: Partial<PlanDay>, scaleKm = 12) {
        const { container } = render(
            <DayCellBody
                day={day(overrides)}
                today={TODAY}
                scaleKm={scaleKm}
            />,
        );
        return { container, ...bars(container) };
    }

    it.each([
        ['easy', 'bg-leaf'],
        ['tempo', 'bg-citrus'],
        ['interval', 'bg-ember'],
    ])('draws a %s day in its effort color', (session_type, fill) => {
        const { day: bar } = renderBody({ date: TOMORROW, session_type });

        expect(bar?.firstElementChild).toHaveClass(fill);
    });

    it.each([
        [6, '50%'],
        [0.5, '12%'],
    ])(
        "sizes a %s km bar against the week's longest day, with a floor",
        (distance_km, height) => {
            const { day: bar } = renderBody({ date: TOMORROW, distance_km });

            expect(bar).toHaveStyle({ height });
        },
    );

    it('draws a past day cut short as one solid bar, as tall as what was run', () => {
        const { day: bar, ran } = renderBody({
            date: YESTERDAY,
            status: 'partial',
            actual_km: 3,
            prescribed_km: 6,
        });

        expect(screen.getByText('3.0')).toHaveClass('font-extrabold');
        expect(bar).toHaveStyle({ height: '25%' });
        expect(ran).toHaveStyle({ height: '100%' });
    });

    it.each([
        ['missed', { status: 'missed' as const }],
        ['skipped', { status: 'skip' as const, skipped: true }],
        ['zero-distance', { status: 'missed' as const, actual_km: 0 }],
    ])(
        'draws a past %s day as a hollow bar at its planned height, with no number',
        (_, overrides) => {
            const {
                container,
                day: bar,
                missed,
            } = renderBody({
                date: YESTERDAY,
                prescribed_km: 6,
                ...overrides,
            });

            expect(missed).toHaveClass('border-dashed');
            expect(missed).toHaveStyle({ height: '50%' });
            expect(bar).toBeNull();
            expect(container).toHaveTextContent(/^sun$/);
        },
    );

    it('shows what was run on a day that still counts as missed', () => {
        const { day: bar, missed } = renderBody({
            date: YESTERDAY,
            status: 'missed',
            actual_km: 1.2,
            prescribed_km: 6,
        });

        expect(screen.getByText('1.2')).toBeInTheDocument();
        expect(bar).toHaveStyle({ height: '12%' });
        expect(missed).toBeNull();
    });

    it("keeps today's two tones for what is left", () => {
        const { day: bar, ran } = renderBody({
            date: TODAY,
            status: 'partial',
            actual_km: 3,
            prescribed_km: 6,
        });

        expect(screen.getByText('3.0')).toHaveClass('font-extrabold');
        expect(bar).toHaveStyle({ height: '50%' });
        expect(ran).toHaveStyle({ height: '50%' });
    });

    it('leaves today faint until it is run', () => {
        const { ran, missed } = renderBody({ date: TODAY });

        expect(screen.getByText('6.0')).not.toHaveClass('font-extrabold');
        expect(ran).toBeNull();
        expect(missed).toBeNull();
    });

    it('fills the whole bar when more was run than planned', () => {
        const { day: bar, ran } = renderBody(
            { date: TODAY, actual_km: 9, prescribed_km: 6 },
            9,
        );

        expect(bar).toHaveStyle({ height: '100%' });
        expect(ran).toHaveStyle({ height: '100%' });
    });

    it('prefers the prescribed km over the redistributed distance', () => {
        renderBody({ date: TODAY, distance_km: 9, prescribed_km: 6 });

        expect(screen.getByText('6.0')).toBeInTheDocument();
    });

    it('leaves a day still ahead faint, with its planned km', () => {
        const { ran } = renderBody({
            date: TOMORROW,
            distance_km: 8,
            actual_km: 8,
        });

        expect(screen.getByText('8.0')).not.toHaveClass('font-extrabold');
        expect(ran).toBeNull();
    });

    it.each([YESTERDAY, TODAY, TOMORROW])(
        'draws a rest day on %s as a flat line with no number',
        (date) => {
            const { container, rest } = renderBody({
                date,
                session_type: 'rest',
            });

            expect(defined(rest)).toHaveClass('h-1');
            expect(container).toHaveTextContent(/^(sun|mon|tue)$/);
        },
    );

    it('draws a run on a rest day as a neutral bar, since the plan gave it no effort', () => {
        const { day: bar, ran } = renderBody(
            {
                date: YESTERDAY,
                session_type: 'rest',
                status: 'done',
                ran_anyway: true,
                actual_km: 4.2,
            },
            8.4,
        );

        expect(screen.getByText('4.2')).toBeInTheDocument();
        expect(bar).toHaveStyle({ height: '50%' });
        expect(ran).toHaveStyle({ height: '100%' });
        expect(ran).toHaveClass('bg-text-3');
    });

    it.each(['done', 'partial', 'missed', 'overreached', 'skip'] as const)(
        'puts no mark beside the weekday of a %s day',
        (status) => {
            const { container } = renderBody({ date: YESTERDAY, status });

            expect(container.querySelector('[data-icon]')).toBeNull();
        },
    );
});

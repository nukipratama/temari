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
    it.each([
        ['easy', 'bg-leaf'],
        ['tempo', 'bg-citrus'],
        ['interval', 'bg-ember'],
    ])('draws a %s day in its effort color', (session_type, fill) => {
        const { container } = render(
            <DayCellBody
                day={day({ session_type })}
                hasElapsed={false}
                scaleKm={10}
            />,
        );

        expect(bars(container).day?.firstElementChild).toHaveClass(fill);
    });

    it("sizes the bar against the week's longest day, with a floor for a short one", () => {
        const { container, rerender } = render(
            <DayCellBody
                day={day({ distance_km: 6 })}
                hasElapsed={false}
                scaleKm={12}
            />,
        );
        expect(bars(container).day).toHaveStyle({ height: '50%' });

        rerender(
            <DayCellBody
                day={day({ distance_km: 0.5 })}
                hasElapsed={false}
                scaleKm={12}
            />,
        );
        expect(bars(container).day).toHaveStyle({ height: '12%' });
    });

    it('prints what was run in bold and fills the bar only that far', () => {
        const { container } = render(
            <DayCellBody
                day={day({ status: 'partial', actual_km: 3, prescribed_km: 6 })}
                hasElapsed
                scaleKm={6}
            />,
        );

        expect(screen.getByText('3.0')).toHaveClass('font-extrabold');
        expect(bars(container).ran).toHaveStyle({ height: '50%' });
    });

    it('fills the whole bar when more was run than planned', () => {
        const { container } = render(
            <DayCellBody
                day={day({ actual_km: 9, prescribed_km: 6 })}
                hasElapsed
                scaleKm={9}
            />,
        );

        expect(bars(container).day).toHaveStyle({ height: '100%' });
        expect(bars(container).ran).toHaveStyle({ height: '100%' });
    });

    it('prefers the prescribed km over the redistributed distance', () => {
        render(
            <DayCellBody
                day={day({ distance_km: 9, prescribed_km: 6 })}
                hasElapsed
                scaleKm={9}
            />,
        );

        expect(screen.getByText('6.0')).toBeInTheDocument();
    });

    it('leaves a day still ahead faint, with its planned km and no glyph', () => {
        const { container } = render(
            <DayCellBody
                day={day({ distance_km: 8, actual_km: 8 })}
                hasElapsed={false}
                scaleKm={8}
            />,
        );

        expect(screen.getByText('8.0')).not.toHaveClass('font-extrabold');
        expect(bars(container).ran).toBeNull();
        expect(container.querySelector('[data-icon]')).toBeNull();
    });

    it('draws a rest day as a flat line with no number', () => {
        const { container } = render(
            <DayCellBody
                day={day({ session_type: 'rest' })}
                hasElapsed
                scaleKm={8}
            />,
        );

        expect(defined(bars(container).rest)).toHaveClass('h-1');
        expect(container).toHaveTextContent(/^Mon$/i);
    });

    it('draws a run on a rest day as a neutral bar, since the plan gave it no effort', () => {
        const { container } = render(
            <DayCellBody
                day={day({
                    session_type: 'rest',
                    status: 'done',
                    ran_anyway: true,
                    actual_km: 4.2,
                })}
                hasElapsed
                scaleKm={8.4}
            />,
        );

        expect(screen.getByText('4.2')).toBeInTheDocument();
        expect(bars(container).day).toHaveStyle({ height: '50%' });
        expect(bars(container).ran).toHaveStyle({ height: '100%' });
        expect(bars(container).ran).toHaveClass('bg-text-3');
    });

    it('shows the status glyph beside the weekday', () => {
        const { container } = render(
            <DayCellBody
                day={day({ status: 'missed' })}
                hasElapsed
                scaleKm={6}
            />,
        );

        expect(
            container.querySelector('[data-icon="X"]')?.parentElement,
        ).toHaveTextContent(/^Mon$/i);
    });
});

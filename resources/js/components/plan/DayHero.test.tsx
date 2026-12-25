import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { EditablePlanDay } from '@/lib/plan';

import { editablePlanDay } from '@/components/catalogue/fixtures';

import DayHero from './DayHero';

function renderHero(overrides: Partial<EditablePlanDay> = {}) {
    const day = editablePlanDay({
        id: 4,
        date: '2026-06-18',
        session_type: 'tempo',
        status: 'planned',
        ...overrides,
    });
    const handlers = { onMove: vi.fn(), onSkip: vi.fn(), onUnskip: vi.fn() };
    render(
        <>
            <button type="button" role="tab" id="thu">
                thu
            </button>
            <DayHero
                id="panel"
                labelledBy="thu"
                day={day}
                weekDays={[day]}
                today="2026-06-17"
                raceCard={null}
                nextDate="2026-06-18"
                {...handlers}
            />
        </>,
    );

    return handlers;
}

describe('DayHero', () => {
    it("is the panel its bar names, painted in the day's effort", () => {
        renderHero();

        const panel = screen.getByRole('tabpanel', { name: 'thu' });
        expect(panel.querySelector('[data-tone]')).toHaveAttribute(
            'data-tone',
            'steady',
        );
        expect(panel).toHaveTextContent('thu, jun 18 · next up');
    });

    it('skips in one tap', () => {
        const { onSkip } = renderHero({
            actions: { move: false, skip: true, restore: false },
        });
        fireEvent.click(screen.getByRole('button', { name: 'skip' }));

        expect(onSkip).toHaveBeenCalledOnce();
    });

    it('keeps the flag on the day', () => {
        renderHero();

        expect(
            within(screen.getByRole('tabpanel')).getByRole('button', {
                name: 'flag this day',
            }),
        ).toBeInTheDocument();
    });

    it('opens the full session under the hero and folds it again', () => {
        renderHero({ purpose: 'comfortably hard.' });
        expect(screen.queryByText('comfortably hard.')).toBeNull();

        const toggle = screen.getByRole('button', { name: /full session/ });
        fireEvent.click(toggle);
        expect(screen.getByText('comfortably hard.')).toBeVisible();
        expect(toggle).toHaveAttribute('aria-expanded', 'true');

        fireEvent.click(toggle);
        expect(screen.queryByText('comfortably hard.')).toBeNull();
    });

    it('offers nothing to open or edit on a plain rest day', () => {
        renderHero({ session_type: 'rest', distance_km: 0, segments: [] });

        expect(
            within(screen.getByRole('tabpanel')).getAllByRole('button'),
        ).toHaveLength(1);
    });
});

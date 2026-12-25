import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { EditablePlanDay } from '@/lib/plan';

import { editablePlanDay } from '@/components/catalogue/fixtures';
import { defined } from '@/test/defined';

import DayActions from './DayActions';

const TODAY = '2026-06-17';

/** Thursday's tempo, with Fri/Sat rest days it could move onto. */
const WEEK: EditablePlanDay[] = [
    editablePlanDay({
        id: 1,
        date: '2026-06-18',
        session_type: 'tempo',
        actions: { move: true, skip: true, restore: false },
        move_targets: ['2026-06-19', '2026-06-20'],
    }),
    editablePlanDay({ id: 2, date: '2026-06-19', session_type: 'rest' }),
    editablePlanDay({ id: 3, date: '2026-06-20', session_type: 'rest' }),
];

function renderActions(
    overrides: Partial<Parameters<typeof DayActions>[0]> = {},
) {
    const props = {
        day: defined(WEEK[0]),
        weekDays: WEEK,
        onMove: vi.fn(),
        onSkip: vi.fn(),
        onUnskip: vi.fn(),
        ...overrides,
    };
    render(<DayActions {...props} />);

    return props;
}

describe('DayActions', () => {
    it('offers the budget-dropped fast finish back, stating its cost', () => {
        renderActions({
            day: editablePlanDay({
                session_type: 'long',
                override: {
                    kind: 'budget_drop',
                    state: 'offered',
                    label: "bring it back · 15 hard min over this week's cap",
                    reason: 'this week has 0 of its 60 hard minutes left, and this needs 15.',
                },
            }),
        });

        expect(
            screen.getByRole('button', {
                name: "bring it back · 15 hard min over this week's cap",
            }),
        ).toBeInTheDocument();
    });

    it('brings a skipped session back through the caller', () => {
        const { onUnskip } = renderActions({
            day: editablePlanDay({
                skipped: true,
                actions: { move: false, skip: false, restore: true },
            }),
        });

        fireEvent.click(screen.getByRole('button', { name: 'restore' }));

        expect(onUnskip).toHaveBeenCalledOnce();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('does not offer restoration when the edit rules withhold it', () => {
        renderActions({ day: editablePlanDay({ skipped: true }) });

        expect(
            screen.queryByRole('button', { name: 'restore' }),
        ).not.toBeInTheDocument();
    });

    it('keeps restoration accessible without segments or move targets', () => {
        const session = editablePlanDay({
            session_type: 'easy',
            skipped: true,
            segments: [],
            actions: { move: false, skip: false, restore: true },
        });
        renderActions({ day: session, weekDays: [session] });

        expect(
            screen.getByRole('button', { name: 'restore' }),
        ).toBeInTheDocument();
    });

    it('offers move and skip on a day still ahead', () => {
        renderActions();

        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /^skip$/i }),
        ).toBeInTheDocument();
    });

    it('offers move and skip on today when the edit rules allow them', () => {
        renderActions({
            day: editablePlanDay({
                date: TODAY,
                actions: { move: true, skip: true, restore: false },
                move_targets: ['2026-06-19'],
            }),
        });

        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /^skip$/i }),
        ).toBeInTheDocument();
    });

    it('offers move alone on an unrun past day of this week', () => {
        renderActions({
            day: editablePlanDay({
                date: '2026-06-16',
                status: 'missed',
                actions: { move: true, skip: false, restore: false },
                move_targets: ['2026-06-19'],
            }),
        });

        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('offers neither when the edit rules withhold both', () => {
        renderActions({
            day: editablePlanDay({ date: '2026-06-15', status: 'done' }),
        });

        expect(
            screen.queryByRole('button', { name: /^move$/i }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('offers neither move nor skip on a rest day with a logged run', () => {
        renderActions({
            day: editablePlanDay({
                id: 2,
                date: '2026-06-19',
                session_type: 'rest',
                segments: [],
                distance_km: 0,
                status: 'done',
                ran_anyway: true,
                actual_km: 5,
                activities: [
                    { id: 7, km: 5, seconds: 1800, started_at: '06:00' },
                ],
            }),
        });

        expect(
            screen.queryByRole('button', { name: /^move$/i }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('does not offer skip twice on an already-excused day', () => {
        renderActions({
            day: editablePlanDay({
                skipped: true,
                actions: { move: true, skip: false, restore: true },
                move_targets: ['2026-06-19'],
            }),
        });

        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('skips through to the caller', () => {
        const { onSkip } = renderActions();
        fireEvent.click(screen.getByRole('button', { name: /^skip$/i }));

        expect(onSkip).toHaveBeenCalledOnce();
    });

    it("offers a weekday picker whose only enabled targets are the day's move targets", () => {
        renderActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));

        expect(screen.getByRole('button', { name: 'fri' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'sat' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'thu' })).toBeDisabled();
    });

    it('moves onto the picked day and closes the picker', () => {
        const { onMove } = renderActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
        fireEvent.click(screen.getByRole('button', { name: 'fri' }));

        expect(onMove).toHaveBeenCalledWith('2026-06-19');
        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
    });

    it('offers a training day as a swap and warns which hard day a target sits beside', () => {
        const long = editablePlanDay({
            id: 5,
            date: '2026-06-21',
            session_type: 'long',
        });
        const tempo = editablePlanDay({
            ...defined(WEEK[0]),
            move_targets: ['2026-06-19', '2026-06-21'],
            move_warnings: {
                '2026-06-19': { beside: '2026-06-18', session_type: 'tempo' },
            },
        });
        renderActions({ day: tempo, weekDays: [...WEEK, long] });
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));

        const friday = screen.getByRole('button', { name: 'fri' });
        expect(friday).toHaveAttribute(
            'title',
            "move to fri, beside thu's tempo",
        );
        expect(friday).toHaveClass('border-dashed');
        expect(screen.getByRole('button', { name: 'sun' })).toHaveAttribute(
            'title',
            "swap with sun's long run",
        );
        expect(screen.getByRole('button', { name: 'sun' })).not.toHaveClass(
            'border-dashed',
        );
        expect(
            screen.getByText("fri · beside thu's tempo"),
        ).toBeInTheDocument();
    });

    it('enables a past rest day the edit rules offer as a target', () => {
        const pastRest = editablePlanDay({
            id: 4,
            date: '2026-06-15',
            session_type: 'rest',
            segments: [],
            distance_km: 0,
        });
        const missed = editablePlanDay({
            date: '2026-06-16',
            status: 'missed',
            actions: { move: true, skip: false, restore: false },
            move_targets: ['2026-06-15'],
        });
        renderActions({ day: missed, weekDays: [pastRest, missed] });
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));

        expect(screen.getByRole('button', { name: 'mon' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'tue' })).toBeDisabled();
    });

    it('hides move when the edit rules offer no target', () => {
        const noTargets = [editablePlanDay({ id: 1, date: '2026-06-18' })];
        renderActions({ day: noTargets[0], weekDays: noTargets });

        expect(
            screen.queryByRole('button', { name: /^move$/i }),
        ).not.toBeInTheDocument();
    });

    it('closes the picker again from the same pill', () => {
        renderActions();
        const move = screen.getByRole('button', { name: 'move' });
        expect(move).toHaveAttribute('aria-expanded', 'false');

        fireEvent.click(move);
        expect(move).toHaveAttribute('aria-expanded', 'true');

        fireEvent.click(move);
        expect(screen.queryByRole('button', { name: 'fri' })).toBeNull();
    });

    it("eases a day the athlete took back again from the hero's own row", () => {
        vi.mocked(router.delete).mockClear();
        renderActions({
            day: editablePlanDay({
                id: 7,
                override: {
                    kind: 'readiness_ease',
                    state: 'taken',
                    note: 'you chose to run this one as written.',
                    undoable: true,
                },
            }),
        });
        fireEvent.click(screen.getByRole('button', { name: 'ease it again' }));

        expect(vi.mocked(router).delete.mock.calls[0]?.[0]).toBe(
            '/plan/sessions/7/override',
        );
    });
});

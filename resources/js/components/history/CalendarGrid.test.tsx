import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { WeeklySnapshotWithRecap } from '@/types/inertia';

import {
    chunkIntoWeeks,
    type CalendarCell,
    type WeekRow,
} from '@/pages/Activities/useCalendar';
import { defined } from '@/test/defined';
import { makeUser, setMockPage } from '@/test/setup';

import CalendarGrid from './CalendarGrid';

function cellsFor(
    rows: Array<Partial<CalendarCell> & Pick<CalendarCell, 'date' | 'day'>>,
): CalendarCell[] {
    return rows.map((r) => ({
        is_current_month: true,
        is_today: false,
        distance_km: null,
        pace_sec_per_km: null,
        avg_hr: null,
        mood: null,
        rarity: null,
        activity_id: null,
        effort: null,
        runs: [],
        ...r,
    }));
}

function weekFor(
    rows: Array<Partial<CalendarCell> & Pick<CalendarCell, 'date' | 'day'>>,
): WeekRow {
    return defined(chunkIntoWeeks(cellsFor(rows))[0]);
}

const PLAIN_WEEK = weekFor([
    {
        date: '2026-05-04',
        day: 4,
        distance_km: 8,
        activity_id: 55,
        effort: 'hard',
        runs: [
            {
                activity_id: 55,
                name: 'long run',
                distance_km: 8,
                pace_sec_per_km: 330,
                effort: 'hard',
                mood: 'blazing',
            },
        ],
    },
    { date: '2026-05-05', day: 5 },
    { date: '2026-05-06', day: 6 },
    { date: '2026-05-07', day: 7, is_today: true },
    { date: '2026-05-08', day: 8 },
    { date: '2026-05-09', day: 9 },
    { date: '2026-05-10', day: 10, is_current_month: false },
]);

function snapshot(
    overrides: Partial<WeeklySnapshotWithRecap> = {},
): WeeklySnapshotWithRecap {
    return {
        id: 7,
        user_id: 1,
        week_ending: '2026-05-10',
        distance_km: 8,
        runs: 1,
        weekly_trimp: 90,
        atl_7d: 44.5,
        ctl_42d: 42,
        form: -2.5,
        form_status: 'optimal',
        avg_decoupling: 3.2,
        avg_decoupling_v2: 3.2,
        monotony: 1.2,
        strain: 384,
        is_current_week: false,
        is_chain_head: true,
        recap_analysis: {
            id: 1,
            status: 'done',
            content: 'Steady week, one strong effort.',
            title: null,
            type: 'weekly_recap',
            subject_type: 'weekly_snapshot',
            subject_id: 7,
            discriminator: null,
        },
        ...overrides,
    };
}

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser({ name: 'Ada', first_name: 'Ada' }) },
        flash: {},
        demoLoginEnabled: false,
    });
});

describe('CalendarGrid', () => {
    it('draws a row naming the week and seven day bars', () => {
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );

        expect(screen.getByText('may 4–10')).toBeInTheDocument();
        expect(screen.getByText('8.0 km · 1 run')).toBeInTheDocument();
        expect(screen.getByText('8.0')).toBeInTheDocument();
        for (const day of ['4', '5', '6', '7', '8', '9', '10']) {
            expect(screen.getByText(day)).toBeInTheDocument();
        }
    });

    it("colors the day's bar with its hardest effort", () => {
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );
        expect(
            screen
                .getByRole('link', { name: /^may 4[,:]/ })
                .querySelector('.bg-ember'),
        ).toBeInTheDocument();
    });

    it('rings today in lime', () => {
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );
        const todayCell = screen.getByLabelText('may 7 (today): no run');
        expect(
            todayCell.querySelector('.ring-icon-accent'),
        ).toBeInTheDocument();
    });

    it('gives an unexcused planned rest day the dashed rest marker', () => {
        const week = weekFor([
            { date: '2026-05-04', day: 4, effort: 'rest' },
            { date: '2026-05-05', day: 5 },
            { date: '2026-05-06', day: 6 },
            { date: '2026-05-07', day: 7 },
            { date: '2026-05-08', day: 8 },
            { date: '2026-05-09', day: 9 },
            { date: '2026-05-10', day: 10 },
        ]);
        render(
            <CalendarGrid
                weeks={[week]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );
        const cell = screen.getByLabelText('may 4: planned rest');
        expect(
            cell.querySelector('.border-dashed.border-border-strong'),
        ).toBeInTheDocument();
    });

    it('draws a run that logged no distance as a run, not as an empty day', () => {
        const week = weekFor([
            {
                date: '2026-05-04',
                day: 4,
                activity_id: 91,
                effort: 'easy',
                runs: [
                    {
                        activity_id: 91,
                        name: 'treadmill',
                        distance_km: null,
                        pace_sec_per_km: null,
                        effort: 'easy',
                        mood: null,
                    },
                ],
            },
        ]);
        render(
            <CalendarGrid
                weeks={[week]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );
        const cell = screen.getByRole('link', { name: 'may 4: 0.0 km, easy' });
        expect(cell).toHaveTextContent('0.0');
        expect(cell.querySelector('.bg-leaf')).toBeInTheDocument();
        expect(cell.querySelector('.bg-border')).not.toBeInTheDocument();
    });

    it('gives a day with no run and no plan just a muted date, no marker', () => {
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );
        const cell = screen.getByLabelText('may 5: no run');
        expect(
            cell.querySelector(
                '.bg-leaf, .bg-citrus, .bg-ember, .border-dashed',
            ),
        ).not.toBeInTheDocument();
    });

    describe('tap behavior', () => {
        it('links a single-run day straight to its activity detail', () => {
            render(
                <CalendarGrid
                    weeks={[PLAIN_WEEK]}
                    snapshotsByWeek={new Map()}
                    onOpenKey={vi.fn()}
                    onOpenDay={vi.fn()}
                />,
            );
            expect(
                screen.getByRole('link', { name: /^may 4[,:]/ }),
            ).toHaveAttribute('href', '/activities/55');
        });

        it('opens the multi-run sheet callback for a 2+ run day', () => {
            const onOpenDay = vi.fn();
            const week = weekFor([
                {
                    date: '2026-05-04',
                    day: 4,
                    distance_km: 12,
                    activity_id: null,
                    effort: 'hard',
                    runs: [
                        {
                            activity_id: 1,
                            name: 'a',
                            distance_km: 8,
                            pace_sec_per_km: 300,
                            effort: 'hard',
                            mood: null,
                        },
                        {
                            activity_id: 2,
                            name: 'b',
                            distance_km: 4,
                            pace_sec_per_km: 320,
                            effort: 'easy',
                            mood: null,
                        },
                    ],
                },
                { date: '2026-05-05', day: 5 },
                { date: '2026-05-06', day: 6 },
                { date: '2026-05-07', day: 7 },
                { date: '2026-05-08', day: 8 },
                { date: '2026-05-09', day: 9 },
                { date: '2026-05-10', day: 10 },
            ]);
            render(
                <CalendarGrid
                    weeks={[week]}
                    snapshotsByWeek={new Map()}
                    onOpenKey={vi.fn()}
                    onOpenDay={onOpenDay}
                />,
            );

            fireEvent.click(screen.getByRole('button', { name: /^may 4[,:]/ }));
            expect(onOpenDay).toHaveBeenCalledWith(week.days[0]);
        });

        it('is inert (no link, no button) for an empty day', () => {
            render(
                <CalendarGrid
                    weeks={[PLAIN_WEEK]}
                    snapshotsByWeek={new Map()}
                    onOpenKey={vi.fn()}
                    onOpenDay={vi.fn()}
                />,
            );
            const cell = screen.getByLabelText('may 5: no run');
            expect(cell.tagName).toBe('DIV');
        });
    });

    it('opens the effort key from the button under the grid', () => {
        const onOpenKey = vi.fn();
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map()}
                onOpenKey={onOpenKey}
                onOpenDay={vi.fn()}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'effort key' }));

        expect(onOpenKey).toHaveBeenCalledOnce();
    });

    it('draws the week row as plain text when the week has no recap', () => {
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );
        expect(
            screen.queryByRole('button', { name: /may 4–10/ }),
        ).not.toBeInTheDocument();
    });

    it("reveals Temari's weekly narration when the week row is opened", () => {
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map([[PLAIN_WEEK.weekEnding, snapshot()]])}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );

        expect(
            screen.queryByText(/Steady week, one strong effort/),
        ).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /may 4–10/ }));

        expect(
            screen.getByText(/Steady week, one strong effort/),
        ).toBeInTheDocument();
    });

    it('reads the week by rule when a closed week has no recap or numbers', () => {
        const bare = snapshot({
            form: null,
            form_status: null,
            avg_decoupling_v2: null,
        });
        bare.recap_analysis = {
            ...bare.recap_analysis,
            status: 'pending',
            content: null,
        };
        render(
            <CalendarGrid
                weeks={[PLAIN_WEEK]}
                snapshotsByWeek={new Map([[PLAIN_WEEK.weekEnding, bare]])}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /may 4–10/ }));

        expect(
            screen.getByText('you ran 1x this week for 8.0 km.'),
        ).toBeInTheDocument();
    });

    it('stacks a segment per run in proportion to its distance, up to the grid height', () => {
        const breakdown = (activity_id: number, distance_km: number) => ({
            activity_id,
            name: 'run',
            distance_km,
            pace_sec_per_km: 300,
            effort: 'easy' as const,
            mood: null,
        });
        const week = weekFor([
            {
                date: '2026-05-04',
                day: 4,
                distance_km: 12,
                effort: 'easy',
                runs: [breakdown(1, 9), breakdown(2, 3)],
            },
            {
                date: '2026-05-05',
                day: 5,
                distance_km: 6,
                effort: 'easy',
                runs: [breakdown(3, 6)],
            },
        ]);
        render(
            <CalendarGrid
                weeks={[week]}
                snapshotsByWeek={new Map()}
                onOpenKey={vi.fn()}
                onOpenDay={vi.fn()}
            />,
        );

        const bars = (label: RegExp) =>
            Array.from(
                screen
                    .getByLabelText(label)
                    .querySelectorAll<HTMLElement>('.bg-leaf'),
            );
        const stack = bars(/^may 4,/);
        expect(stack.map((bar) => bar.style.flexGrow)).toEqual(['75', '25']);
        expect(defined(stack[0]).parentElement?.style.height).toBe(
            'calc(100% - 1.25rem)',
        );
        expect(defined(bars(/^may 5:/)[0]).parentElement?.style.height).toBe(
            'calc(50% - 0.625rem)',
        );
    });
});

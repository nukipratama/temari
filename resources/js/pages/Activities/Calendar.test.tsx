import type { GlobalEvent, PendingVisit } from '@inertiajs/core';

import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { defined } from '@/test/defined';
import { preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockDeferred, setMockPage } from '@/test/setup';

import Calendar, { type CalendarCell, type MonthlyRecap } from './Calendar';

preloadIslands(
    () => import('@/components/history/DayRunsSheet'),
    () => import('@/components/history/EffortLegend'),
);

function makeRecap(overrides: Partial<MonthlyRecap> = {}): MonthlyRecap {
    return {
        id: 1,
        status: 'done',
        content: 'May was full and the rhythm held steady.',
        title: null,
        type: 'monthly_recap',
        subject_type: 'monthly_recap_user_month',
        subject_id: 1,
        discriminator: '2026-05',
        is_chain_head: true,
        ...overrides,
    };
}

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser({ name: 'Andi', first_name: 'Andi' }) },
        flash: {},
        demoLoginEnabled: false,
    });
    vi.mocked(router.visit).mockClear();
});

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

// Two complete weeks (14 cells) starting Monday — enough to render at least one
// full week row.
const TWO_WEEK_CELLS: CalendarCell[] = cellsFor([
    { date: '2026-04-27', day: 27, is_current_month: false },
    { date: '2026-04-28', day: 28, is_current_month: false },
    { date: '2026-04-29', day: 29, is_current_month: false },
    { date: '2026-04-30', day: 30, is_current_month: false },
    {
        date: '2026-05-01',
        day: 1,
        distance_km: 5,
        activity_id: 100,
        effort: 'easy',
        runs: [
            {
                activity_id: 100,
                name: 'easy run',
                distance_km: 5,
                pace_sec_per_km: 360,
                effort: 'easy',
                mood: 'easy',
            },
        ],
    },
    { date: '2026-05-02', day: 2 },
    { date: '2026-05-03', day: 3 },
    { date: '2026-05-04', day: 4 },
    {
        date: '2026-05-05',
        day: 5,
        distance_km: 7.2,
        activity_id: 101,
        effort: 'hard',
        runs: [
            {
                activity_id: 101,
                name: 'tempo',
                distance_km: 7.2,
                pace_sec_per_km: 320,
                effort: 'hard',
                mood: 'blazing',
            },
        ],
    },
    { date: '2026-05-06', day: 6 },
    {
        date: '2026-05-07',
        day: 7,
        is_today: true,
        distance_km: 3.5,
        activity_id: 102,
        effort: 'easy',
        runs: [
            {
                activity_id: 102,
                name: 'shakeout',
                distance_km: 3.5,
                pace_sec_per_km: 400,
                effort: 'easy',
                mood: 'overloaded',
            },
        ],
    },
    { date: '2026-05-08', day: 8 },
    { date: '2026-05-09', day: 9 },
    { date: '2026-05-10', day: 10 },
]);

const BASE_PROPS = {
    month: '2026-05',
    monthLabel: 'May 2026',
    prevMonth: '2026-04',
    nextMonth: '2026-06',
    todayMonth: '2026-05',
};

const recapRow = () =>
    screen.queryByRole('button', { name: 'how the month went' });

describe('calendar', () => {
    it('shows the AI pause banner while paused, before the deferred recap lands', () => {
        setMockPage({ auth: { user: makeUser() }, aiPaused: true });
        setMockDeferred(['cells', 'weeklySnapshots', 'monthlyRecap']);

        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);

        expect(screen.getByText(/catching our breath/)).toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('renders the month label and the three-letter weekday header', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);
        expect(
            screen.getByRole('heading', { name: 'may 2026' }),
        ).toBeInTheDocument();
        for (const day of ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']) {
            expect(screen.getByText(day)).toBeInTheDocument();
        }
    });

    it('paints the month nav while the grid skeletons', () => {
        setMockDeferred(['cells', 'weeklySnapshots', 'monthlyRecap']);

        const { container } = render(
            <Calendar
                {...BASE_PROPS}
                cells={TWO_WEEK_CELLS}
                monthlyRecap={makeRecap()}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'may 2026' }),
        ).toBeInTheDocument();
        expect(container.querySelectorAll('.skeleton').length).toBeGreaterThan(
            0,
        );
    });

    it('leads with the month: its km, runs, days run and best streak', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);

        expect(screen.getByText('16')).toHaveTextContent('16 km');
        const facts = defined(
            screen.getByText('3 runs').closest<HTMLElement>('ul'),
        );
        expect(
            within(facts)
                .getAllByRole('listitem')
                .map((li) => li.textContent),
        ).toEqual(['3 runs', '3 of 10 days', 'best streak 1']);
    });

    it('holds the figure back until the days arrive', () => {
        render(<Calendar {...BASE_PROPS} />);

        expect(screen.queryByText('0 runs')).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'previous month' }),
        ).toBeInTheDocument();
    });

    it('renders per-week km totals above each week', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);
        expect(screen.getByText('5.0 km · 1 run')).toBeInTheDocument();
        expect(screen.getByText('10.7 km · 2 runs')).toBeInTheDocument();
    });

    it('links the day cell with a single activity to its detail page', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);
        const cellLinks = screen.getAllByRole('link');
        const activityLinks = cellLinks
            .map((el) => el.getAttribute('href') ?? '')
            .filter((href) => href.startsWith('/activities/'));
        expect(activityLinks).toContain('/activities/100');
        expect(activityLinks).toContain('/activities/101');
        expect(activityLinks).toContain('/activities/102');
    });

    it('rings today in the grid, named in its accessible label', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);
        expect(screen.getByLabelText(/may 7 \(today\)/)).toBeInTheDocument();
    });

    it('renders prev / next nav links with correct hrefs and a partial reload', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);
        expect(
            screen.getByRole('link', { name: 'previous month' }),
        ).toHaveAttribute('href', '/history?view=calendar&month=2026-04');
        expect(
            screen.getByRole('link', { name: 'next month' }),
        ).toHaveAttribute('href', '/history?view=calendar&month=2026-06');
    });

    it('offers no way past the month today is in', () => {
        render(
            <Calendar
                {...BASE_PROPS}
                nextMonth={null}
                cells={TWO_WEEK_CELLS}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'previous month' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'next month' }),
        ).not.toBeInTheDocument();
    });

    it('swaps the month blocks for their skeletons while a month reload is in flight', () => {
        render(
            <Calendar
                {...BASE_PROPS}
                cells={TWO_WEEK_CELLS}
                monthlyRecap={makeRecap()}
            />,
        );
        const startCall = [...vi.mocked(router).on.mock.calls]
            .reverse()
            .find(([event]) => event === 'start')!;
        const finishCall = [...vi.mocked(router).on.mock.calls]
            .reverse()
            .find(([event]) => event === 'finish')!;
        const monthVisit = {
            only: [
                'month',
                'monthLabel',
                'prevMonth',
                'nextMonth',
                'cells',
                'weeklySnapshots',
                'monthlyRecap',
            ],
        } as PendingVisit;

        expect(screen.queryByRole('status')).not.toBeInTheDocument();

        act(() => {
            (startCall[1] as (event: GlobalEvent<'start'>) => void)({
                detail: { visit: monthVisit },
            } as GlobalEvent<'start'>);
        });

        expect(screen.getAllByRole('status')).toHaveLength(1);
        expect(recapRow()).toBeNull();
        expect(screen.queryByText('3 runs')).not.toBeInTheDocument();
        expect(screen.queryByText('mon')).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'next month' }),
        ).toBeInTheDocument();

        act(() => {
            (finishCall[1] as (event: GlobalEvent<'finish'>) => void)({
                detail: { visit: monthVisit },
            } as GlobalEvent<'finish'>);
        });

        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        expect(recapRow()).not.toBeNull();
        expect(screen.getByText('3 runs')).toBeInTheDocument();
    });

    it('does not change month on a horizontal swipe', () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);
        const target = screen.getByTestId('calendar-month-area');

        fireEvent.touchStart(target, {
            touches: [{ identifier: 1, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(target, {
            changedTouches: [{ identifier: 1, clientX: 100, clientY: 100 }],
        });

        expect(router.visit).not.toHaveBeenCalled();
    });

    it('keeps the effort key out of sight until the key button is pressed', async () => {
        render(<Calendar {...BASE_PROPS} cells={TWO_WEEK_CELLS} />);

        expect(screen.queryByText('unscored')).not.toBeInTheDocument();
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'effort key' }));

        const dialog = await screen.findByRole('dialog', {
            name: 'effort key',
        });
        for (const word of [
            'easy',
            'steady',
            'hard',
            'unscored',
            'planned rest',
        ]) {
            expect(within(dialog).getByText(word)).toBeInTheDocument();
        }
        expect(screen.queryByText('blazing')).not.toBeInTheDocument();
    });

    it('draws a run-less day as a plain numbered box', () => {
        const cells = cellsFor([
            { date: '2026-05-01', day: 1 },
            { date: '2026-05-02', day: 2 },
            { date: '2026-05-03', day: 3 },
            { date: '2026-05-04', day: 4 },
            { date: '2026-05-05', day: 5 },
            { date: '2026-05-06', day: 6 },
            { date: '2026-05-07', day: 7 },
        ]);
        render(<Calendar {...BASE_PROPS} cells={cells} />);
        expect(screen.getByLabelText('may 1: no run')).toHaveTextContent('1');
    });

    it('opens the multi-run sheet for a 2+ run day instead of linking', async () => {
        const cells = cellsFor([
            {
                date: '2026-05-01',
                day: 1,
                distance_km: 10,
                activity_id: null,
                effort: 'hard',
                runs: [
                    {
                        activity_id: 1,
                        name: 'am',
                        distance_km: 6,
                        pace_sec_per_km: 300,
                        effort: 'hard',
                        mood: null,
                    },
                    {
                        activity_id: 2,
                        name: 'pm',
                        distance_km: 4,
                        pace_sec_per_km: 320,
                        effort: 'easy',
                        mood: null,
                    },
                ],
            },
            { date: '2026-05-02', day: 2 },
            { date: '2026-05-03', day: 3 },
            { date: '2026-05-04', day: 4 },
            { date: '2026-05-05', day: 5 },
            { date: '2026-05-06', day: 6 },
            { date: '2026-05-07', day: 7 },
        ]);
        render(<Calendar {...BASE_PROPS} cells={cells} />);

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: /^may 1,/ }));
        expect(await screen.findByRole('dialog')).toBeInTheDocument();
        expect(screen.getByText('am')).toBeInTheDocument();
        expect(screen.getByText('pm')).toBeInTheDocument();
    });

    it('renders the page chrome even with an empty cells array', () => {
        render(<Calendar {...BASE_PROPS} cells={[]} />);
        expect(
            screen.getByRole('heading', { name: 'may 2026' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'effort key' }),
        ).toBeInTheDocument();
    });

    describe('monthly recap', () => {
        it('opens to the story of a closed month, above the grid', () => {
            render(
                <Calendar
                    {...BASE_PROPS}
                    todayMonth="2026-06"
                    cells={TWO_WEEK_CELLS}
                    monthlyRecap={makeRecap()}
                />,
            );
            const row = defined(recapRow());
            expect(screen.queryByText(/May was full/)).not.toBeInTheDocument();
            expect(row.compareDocumentPosition(screen.getByText('mon'))).toBe(
                Node.DOCUMENT_POSITION_FOLLOWING,
            );

            fireEvent.click(row);

            expect(
                screen.getByText(/May was full and the rhythm held steady\./),
            ).toBeVisible();
        });

        it.each([
            ['the running month', '2026-05', 'pending', false],
            [
                'the running month, even while queued',
                '2026-05',
                'queued',
                false,
            ],
            ['a closed month with no story yet', '2026-06', 'pending', false],
            ['a closed month being written', '2026-06', 'processing', true],
            ['a closed month that failed', '2026-06', 'failed', true],
        ] as const)(
            'offers %s a row only when there is something behind it',
            (_, todayMonth, status, shown) => {
                render(
                    <Calendar
                        {...BASE_PROPS}
                        todayMonth={todayMonth}
                        cells={TWO_WEEK_CELLS}
                        monthlyRecap={makeRecap({ status, content: null })}
                    />,
                );

                expect(recapRow() !== null).toBe(shown);
            },
        );

        it('shows the deferred recap skeleton above the loaded grid', () => {
            setMockDeferred(['monthlyRecap']);
            const { container } = render(
                <Calendar
                    {...BASE_PROPS}
                    cells={TWO_WEEK_CELLS}
                    monthlyRecap={makeRecap()}
                />,
            );
            const skeleton = defined(container.querySelector('.skeleton'));
            expect(
                skeleton.compareDocumentPosition(screen.getByText('mon')),
            ).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
        });

        it('closes an opened recap when the month changes', () => {
            const closed = {
                ...BASE_PROPS,
                todayMonth: '2026-08',
                cells: TWO_WEEK_CELLS,
                monthlyRecap: makeRecap(),
            };
            const { rerender } = render(<Calendar {...closed} />);
            fireEvent.click(defined(recapRow()));

            rerender(
                <Calendar {...closed} month="2026-06" monthLabel="June 2026" />,
            );

            expect(recapRow()).toHaveAttribute('aria-expanded', 'false');
        });
    });
});

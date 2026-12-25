import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { EditablePlanDay, PlanWeek, SeasonSummaryWeek } from '@/lib/plan';

import SeasonTimeline from './SeasonTimeline';

function week(overrides: Partial<SeasonSummaryWeek> = {}): SeasonSummaryWeek {
    return {
        week_start: '2026-06-15',
        phase: 'base',
        zone: 'block',
        type: 'history',
        planned_km: 30,
        actual_km: null,
        sessions: 5,
        adherence_pct: null,
        ...overrides,
    };
}

function day(overrides: Partial<EditablePlanDay> = {}): EditablePlanDay {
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
        flagged: false,
        actions: { move: false, skip: false, restore: false },
        move_targets: [],
        move_warnings: {},
        made_up_on: null,
        pending_drop: null,
        ...overrides,
    };
}

/** An unloaded week, a loaded week behind, this week, a loaded week ahead. */
const SEASON: SeasonSummaryWeek[] = [
    week({ week_start: '2026-06-01' }),
    week({ week_start: '2026-06-08' }),
    week({ week_start: '2026-06-15', type: 'current' }),
    week({ week_start: '2026-06-22', phase: 'build', type: 'lookahead' }),
];

const DETAIL: Record<string, PlanWeek> = {
    '2026-06-08': {
        week_start: '2026-06-08',
        phase: 'base',
        type: 'history',
        hard_budget: null,
        days: [
            day({ id: 11, date: '2026-06-08', status: 'done', actual_km: 6 }),
            day({ id: 12, date: '2026-06-09', status: 'missed' }),
        ],
    },
    '2026-06-15': {
        week_start: '2026-06-15',
        phase: 'base',
        type: 'current',
        hard_budget: null,
        days: [
            day({ id: 21, date: '2026-06-16' }),
            day({ id: 22, date: '2026-06-17' }),
        ],
    },
    '2026-06-22': {
        week_start: '2026-06-22',
        phase: 'build',
        type: 'lookahead',
        hard_budget: null,
        days: [
            day({
                id: 31,
                date: '2026-06-22',
                session_type: 'rest',
                distance_km: 0,
            }),
            day({ id: 32, date: '2026-06-23', session_type: 'tempo' }),
        ],
    },
};

const WEEK_SIZE = { line: 'a steady week.', facts: [] };
const FOCUS = { headline: 'Holding the line.', detail: 'Volume stays put.' };

function renderTimeline(
    overrides: Partial<Parameters<typeof SeasonTimeline>[0]> = {},
) {
    return render(
        <SeasonTimeline
            weeks={SEASON}
            detailByWeekStart={DETAIL}
            today="2026-06-17"
            weekFocus={FOCUS}
            weekSize={WEEK_SIZE}
            onMove={vi.fn()}
            onSkip={vi.fn()}
            onUnskip={vi.fn()}
            onLoadWeek={vi.fn(() => Promise.resolve(false))}
            {...overrides}
        />,
    );
}

const openSeasonWeeks = () =>
    fireEvent.click(screen.getByRole('button', { name: /^season weeks/ }));
const openWhy = () =>
    fireEvent.click(screen.getByRole('button', { name: 'why this week' }));
const shownWeek = () => screen.getByRole('region', { name: /^week/ });
const selectedTab = () =>
    screen
        .getAllByRole('tab')
        .find((tab) => tab.getAttribute('aria-selected') === 'true');
const rowButton = (label: string) =>
    screen
        .getAllByRole('list', { name: /season weeks|weeks ahead/ })
        .flatMap((list) => within(list).getAllByRole('button'))
        .find((button) => button.textContent?.includes(label))!;

describe('SeasonTimeline', () => {
    let scrollIntoView: ReturnType<
        typeof vi.fn<(arg?: boolean | ScrollIntoViewOptions) => void>
    >;

    beforeEach(() => {
        scrollIntoView =
            vi.fn<(arg?: boolean | ScrollIntoViewOptions) => void>();
        Element.prototype.scrollIntoView = scrollIntoView;
    });

    it('renders nothing before a current week exists', () => {
        const { container } = renderTimeline({
            weeks: [week({ type: 'history' })],
        });

        expect(container).toBeEmptyDOMElement();
    });

    it('opens on this week, the next session leading, with every week behind one tap', () => {
        renderTimeline();

        expect(shownWeek()).toHaveAccessibleName('week 3');
        expect(selectedTab()).toHaveAccessibleName(/today/);
        expect(screen.queryByRole('list', { name: 'season weeks' })).toBeNull();

        openWhy();
        expect(screen.getByText('Holding the line.')).toBeInTheDocument();
        expect(screen.getByText(WEEK_SIZE.line)).toBeInTheDocument();

        openSeasonWeeks();
        expect(
            within(
                screen.getByRole('list', { name: 'season weeks' }),
            ).getAllByRole('listitem'),
        ).toHaveLength(3);
        expect(
            within(
                screen.getByRole('list', { name: 'weeks ahead, forecast' }),
            ).getAllByRole('listitem'),
        ).toHaveLength(1);
    });

    it('draws no rail and no behind/ahead clusters', () => {
        renderTimeline();

        expect(screen.queryByText(/weeks? (behind|ahead)/)).toBeNull();
        expect(screen.queryByText(/phase$/)).toBeNull();
    });

    it('swaps a week ahead into the strip and panel, opening on its first session to run', () => {
        renderTimeline();
        openSeasonWeeks();
        fireEvent.click(rowButton('Week 4'));

        expect(shownWeek()).toHaveAccessibleName('week 4');
        expect(selectedTab()).toHaveAccessibleName('tue, 6.0 km, tempo');
        expect(screen.getByRole('tabpanel')).toHaveTextContent('tempo');
        openWhy();
        expect(screen.queryByText('Holding the line.')).not.toBeInTheDocument();
        expect(screen.queryByText(WEEK_SIZE.line)).not.toBeInTheDocument();
        expect(scrollIntoView).toHaveBeenCalledWith({ block: 'start' });
    });

    it('swaps a week behind in, opening on its first day', () => {
        renderTimeline();
        openSeasonWeeks();
        fireEvent.click(rowButton('Week 2'));

        expect(shownWeek()).toHaveAccessibleName('week 2');
        expect(selectedTab()).toHaveAccessibleName('mon, 6.0 km, done');
    });

    it('returns to this week from the pill', () => {
        renderTimeline();
        openSeasonWeeks();
        fireEvent.click(rowButton('Week 2'));
        fireEvent.click(
            screen.getByRole('button', { name: /back to this week/i }),
        );

        expect(shownWeek()).toHaveAccessibleName('week 3');
        expect(selectedTab()).toHaveAccessibleName(/today/);
        expect(
            screen.queryByRole('button', { name: /back to this week/i }),
        ).not.toBeInTheDocument();
    });

    it('loads a week behind the page holds no day rows for, then swaps it in', async () => {
        const oldWeek: PlanWeek = {
            week_start: '2026-06-01',
            phase: 'base',
            type: 'history',
            hard_budget: null,
            days: [day({ id: 1, date: '2026-06-02', status: 'done' })],
        };
        const onLoadWeek = vi.fn(() => Promise.resolve(true));
        const { rerender } = renderTimeline({ onLoadWeek });
        onLoadWeek.mockImplementation(() => {
            rerender(
                <SeasonTimeline
                    weeks={SEASON}
                    detailByWeekStart={{ ...DETAIL, '2026-06-01': oldWeek }}
                    today="2026-06-17"
                    weekFocus={FOCUS}
                    onMove={vi.fn()}
                    onSkip={vi.fn()}
                    onUnskip={vi.fn()}
                    onLoadWeek={onLoadWeek}
                />,
            );

            return Promise.resolve(true);
        });

        openSeasonWeeks();
        fireEvent.click(rowButton('Week 1'));

        expect(onLoadWeek).toHaveBeenCalledWith('2026-06-01');
        await waitFor(() => expect(shownWeek()).toHaveAccessibleName('week 1'));
        expect(selectedTab()).toHaveAccessibleName(/^tue.*done$/);
    });

    it('keeps the week picked while a week behind was still loading', async () => {
        let finishLoad: (loaded: boolean) => void = () => {};
        const onLoadWeek = vi.fn(
            () =>
                new Promise<boolean>((resolve) => {
                    finishLoad = resolve;
                }),
        );
        renderTimeline({ onLoadWeek });

        openSeasonWeeks();
        fireEvent.click(rowButton('Week 1'));
        fireEvent.click(rowButton('Week 2'));
        finishLoad(true);

        await waitFor(() =>
            expect(rowButton('Week 1')).toHaveAttribute('aria-busy', 'false'),
        );
        expect(shownWeek()).toHaveAccessibleName('week 2');
    });

    it('stays on this week when a week behind has no day rows to load', async () => {
        const onLoadWeek = vi.fn(() => Promise.resolve(false));
        renderTimeline({ onLoadWeek });

        openSeasonWeeks();
        fireEvent.click(rowButton('Week 1'));

        expect(rowButton('Week 1')).toHaveAttribute('aria-busy', 'true');
        await waitFor(() =>
            expect(rowButton('Week 1')).toHaveAttribute('aria-busy', 'false'),
        );
        expect(shownWeek()).toHaveAccessibleName('week 3');
    });

    it('opens on the week and day /plan?day= asked for, even outside this week', () => {
        renderTimeline({ focusDay: '2026-06-09' });

        expect(shownWeek()).toHaveAccessibleName('week 2');
        expect(selectedTab()).toHaveAccessibleName('tue, 6.0 km, missed');
        expect(scrollIntoView).not.toHaveBeenCalled();
    });

    it('selects the asked-for day in this week too', () => {
        renderTimeline({ focusDay: '2026-06-16' });

        expect(shownWeek()).toHaveAccessibleName('week 3');
        expect(selectedTab()).toHaveAccessibleName('tue, 6.0 km, easy');
    });

    it('does not jump back to the asked-for day after moving on', () => {
        renderTimeline({ focusDay: '2026-06-09' });
        fireEvent.click(
            screen.getByRole('button', { name: /back to this week/i }),
        );
        openSeasonWeeks();
        fireEvent.click(rowButton('Week 2'));

        expect(selectedTab()).toHaveAccessibleName('mon, 6.0 km, done');
    });

    it("names next week's size without opening the weeks", () => {
        renderTimeline({ forecast: [{ week_start: '2026-06-22', km: 32.2 }] });

        expect(
            screen.getByRole('button', { name: /^season weeks/ }),
        ).toHaveTextContent('32.2 km next');
    });
});

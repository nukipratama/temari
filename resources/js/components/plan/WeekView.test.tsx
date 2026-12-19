import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import type { EditablePlanDay, SeasonSummaryWeek } from '@/lib/plan';

import { getJson, postJson } from '@/lib/http';
import {
    clearNavigationMemory,
    readPlanSelectedDay,
} from '@/lib/navigationMemory';
import { defined } from '@/test/defined';

import WeekView from './WeekView';

/** Move and skip sit behind the day panel's "more actions" overflow. */
function openMoreActions() {
    const more = screen.queryByRole('button', { name: 'more actions' });
    if (more?.getAttribute('aria-expanded') === 'false') {
        fireEvent.click(more);
    }
}

vi.mock('@/lib/http', () => ({
    getJson: vi.fn().mockResolvedValue({ ok: false }),
    postJson: vi.fn().mockResolvedValue({ ok: true }),
}));

const TODAY = '2026-06-17';

function day(overrides: Partial<EditablePlanDay> = {}): EditablePlanDay {
    return {
        id: 1,
        date: '2026-06-15',
        phase: 'base',
        session_type: 'easy',
        segments: [
            {
                key: 'main',
                minutes: 30,
                zone: 'Z2',
                pace_label: 'easy',
                km: 5,
                pace_sec_per_km: 360,
            },
        ],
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

/** Mon done, Tue missed, Wed today (easy), Thu tempo, Fri rest. */
const WEEK: EditablePlanDay[] = [
    day({
        id: 1,
        date: '2026-06-15',
        status: 'done',
        compliance_score: 100,
        actual_km: 6,
        prescribed_km: 6,
        activities: [{ id: 91, km: 6, seconds: 2160, started_at: '06:00' }],
    }),
    day({
        id: 2,
        date: '2026-06-16',
        status: 'missed',
        compliance_score: 0,
        prescribed_km: 7,
    }),
    day({ id: 3, date: '2026-06-17' }),
    day({
        id: 4,
        date: '2026-06-18',
        session_type: 'tempo',
        distance_km: 8,
        actions: { move: true, skip: true, restore: false },
        move_targets: ['2026-06-19'],
    }),
    day({
        id: 5,
        date: '2026-06-19',
        session_type: 'rest',
        segments: [],
        distance_km: 0,
    }),
];

function summaryWeek(
    overrides: Partial<SeasonSummaryWeek> = {},
): SeasonSummaryWeek {
    return {
        week_start: '2026-06-15',
        phase: 'base',
        zone: 'block',
        type: 'current',
        planned_km: 30.4,
        actual_km: 12,
        sessions: 5,
        adherence_pct: null,
        ...overrides,
    };
}

function renderWeek(overrides: Partial<Parameters<typeof WeekView>[0]> = {}) {
    const onMove = vi.fn();
    const onSkip = vi.fn();
    const onUnskip = vi.fn();
    const props = {
        week: summaryWeek(),
        weekNumber: 3,
        days: WEEK,
        today: TODAY,
        focus: null,
        onMove,
        onSkip,
        onUnskip,
        ...overrides,
    };
    const { rerender } = render(<WeekView {...props} />);
    return {
        onMove,
        onSkip,
        onUnskip,
        rerender: (next: Partial<Parameters<typeof WeekView>[0]>) =>
            rerender(<WeekView {...props} {...next} />),
    };
}

const selectedTab = () =>
    screen
        .getAllByRole('tab')
        .find((tab) => tab.getAttribute('aria-selected') === 'true');

describe('WeekView', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        clearNavigationMemory();
    });

    it('opens with the hard-minute wallet when the week carries one, and not otherwise', () => {
        const { rerender } = renderWeek();
        expect(
            screen.queryByText('Hard min this week'),
        ).not.toBeInTheDocument();

        rerender({
            hardBudget: {
                cap_minutes: 60,
                spent_minutes: 29,
                booked_minutes: 15,
                left_minutes: 16,
            },
        });

        expect(screen.getByText('Hard min this week')).toBeInTheDocument();
    });

    it('shows what this week does to next week only when something is at stake', () => {
        const { rerender } = renderWeek();
        expect(
            screen.queryByRole('region', { name: 'next week, as of now' }),
        ).not.toBeInTheDocument();

        rerender({
            nextWeek: {
                state: 'set',
                egregious: false,
                hot_days: [
                    { date: TODAY, session_type: 'easy', over_cap_minutes: 9 },
                ],
                drop: {
                    date: '2026-06-25',
                    session_type: 'tempo',
                    time_trial: false,
                },
                blocker: null,
            },
        });

        expect(
            screen.getByRole('region', { name: 'next week, as of now' }),
        ).toHaveTextContent(/tempo\s*→\s*easy/);
    });

    it('heads the week with its number, dates, target, sessions and adherence', () => {
        renderWeek();

        expect(screen.getByText('Week 3')).toBeInTheDocument();
        expect(screen.getByText('jun 15–21')).toBeInTheDocument();
        expect(
            screen.getByText('30.4 km target · 5 sessions · 50%'),
        ).toBeInTheDocument();
    });

    it('heads a week ahead with its forecast, and nothing until it lands', () => {
        const { rerender } = renderWeek({
            week: summaryWeek({ type: 'lookahead' }),
        });
        expect(screen.queryByText(/km target|forecast/)).toBeNull();
        expect(document.querySelector('.skeleton')?.tagName).toBe('SPAN');

        rerender({
            forecast: [{ week_start: summaryWeek().week_start, km: 33.2 }],
        });

        expect(screen.getByText(/^forecast 33\.2 km/)).toBeInTheDocument();
        expect(screen.queryByText(/km target/)).toBeNull();
    });

    it.each([
        [6.4, false],
        [6.5, true],
    ])(
        'says why the days do not add up to the forecast once the gap is half a km: %s',
        (km, shown) => {
            renderWeek({
                week: summaryWeek({ type: 'lookahead' }),
                days: [day({ distance_km: 6 })],
                forecast: [{ week_start: summaryWeek().week_start, km }],
            });

            expect(
                screen.queryByText(/the days below are sized from/) !== null,
            ).toBe(shown);
        },
    );

    it('heads an eased week with the eased target and the original beside it', () => {
        renderWeek({
            week: summaryWeek({ planned_km: 24.6, eased_from_km: 26.9 }),
        });

        expect(screen.getByText('26.9')).toBeInTheDocument();
        expect(screen.getByText('24.6 km target')).toBeInTheDocument();
    });

    it('marks a deload week and the race week in words', () => {
        renderWeek({
            week: summaryWeek({ phase: 'deload' }),
            raceDate: '2026-06-21',
        });

        expect(screen.getByText('deload week')).toBeInTheDocument();
        expect(screen.getByText('race week')).toBeInTheDocument();
    });

    it('marks a plain week not at all', () => {
        renderWeek({ raceDate: '2026-07-05' });

        expect(screen.queryByText('deload week')).not.toBeInTheDocument();
        expect(screen.queryByText('race week')).not.toBeInTheDocument();
    });

    it('offers the way back only when given one', () => {
        const onBack = vi.fn();
        renderWeek({ week: summaryWeek({ type: 'history' }), onBack });
        fireEvent.click(
            screen.getByRole('button', { name: /back to this week/i }),
        );

        expect(onBack).toHaveBeenCalled();
    });

    it('draws no way back on the current week', () => {
        renderWeek();

        expect(
            screen.queryByRole('button', { name: /back to this week/i }),
        ).not.toBeInTheDocument();
    });

    it('says how another week went without calling it so far', () => {
        renderWeek({ week: summaryWeek({ type: 'history' }) });

        expect(screen.getByText('1 done · 1 missed')).toBeInTheDocument();
    });

    it('opens on today', () => {
        renderWeek();

        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Wed, 6.0 km, easy, today',
        );
        expect(screen.getByRole('tabpanel')).toHaveTextContent(
            'Wed · jun 17 · today',
        );
    });

    it('opens on the first session still to run when the week holds no today', () => {
        renderWeek({ today: '2026-06-10' });

        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Wed, 6.0 km, easy',
        );
    });

    it('falls back to the first day when nothing is left to run', () => {
        renderWeek({
            days: [defined(WEEK[0]), defined(WEEK[4])],
            today: '2026-06-22',
        });

        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Mon, 6.0 km, done',
        );
    });

    it('passes over days already run or missed and excused ones', () => {
        renderWeek({
            days: [
                defined(WEEK[0]),
                defined(WEEK[1]),
                { ...defined(WEEK[2]), skipped: true },
                defined(WEEK[3]),
            ],
            today: '2026-06-10',
        });

        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Thu, 8.0 km, tempo',
        );
    });

    it('swaps the panel to the tile picked', () => {
        renderWeek();
        fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));

        const panel = screen.getByRole('tabpanel');
        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Thu, 8.0 km, tempo',
        );
        expect(panel).toHaveTextContent('Thu · jun 18');
        expect(panel).toHaveTextContent('tempo');
        expect(panel).toHaveAttribute('aria-labelledby', selectedTab()!.id);
        expect(selectedTab()).toHaveAttribute('aria-controls', panel.id);
    });

    it('keeps the selected day when the panel is swiped horizontally', () => {
        renderWeek();
        const panel = screen.getByRole('tabpanel');
        const before = selectedTab()!.getAttribute('aria-label');

        fireEvent.touchStart(panel, {
            touches: [{ identifier: 1, clientX: 200, clientY: 100 }],
        });
        fireEvent.touchEnd(panel, {
            changedTouches: [{ identifier: 1, clientX: 100, clientY: 105 }],
        });

        expect(selectedTab()).toHaveAttribute('aria-label', before);
    });

    it('opens on the day /plan?day= asked for and scrolls the panel into view', () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;

        renderWeek({ focusDay: '2026-06-16' });

        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Tue, 7.0 km, missed',
        );
        expect(scrollIntoView).toHaveBeenCalledWith({ block: 'center' });
    });

    it('restores a saved selected day without changing the scroll position', () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;

        renderWeek({ selectedDay: '2026-06-16' });

        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Tue, 7.0 km, missed',
        );
        expect(scrollIntoView).not.toHaveBeenCalled();
    });

    it('remembers the selected day for this session', () => {
        renderWeek();
        fireEvent.click(screen.getByRole('tab', { name: /^Tue/ }));

        expect(readPlanSelectedDay()).toBe('2026-06-16');
    });

    it('keeps today and stays put when the day asked for is in another week', () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;

        renderWeek({ focusDay: '2026-06-02' });

        expect(selectedTab()).toHaveAttribute(
            'aria-label',
            'Wed, 6.0 km, easy, today',
        );
        expect(scrollIntoView).not.toHaveBeenCalled();
    });

    it('says how the week has gone so far', () => {
        renderWeek();

        expect(
            screen.getByText('1 done · 1 missed so far'),
        ).toBeInTheDocument();
    });

    it('leaves a rest day graded done out of how the week has gone', () => {
        renderWeek({
            days: WEEK.map((d) =>
                d.session_type === 'rest' ? { ...d, status: 'done' } : d,
            ),
        });

        expect(
            screen.getByText('1 done · 1 missed so far'),
        ).toBeInTheDocument();
    });

    it('says nothing about progress before any day is graded', () => {
        renderWeek({ days: [defined(WEEK[2]), defined(WEEK[3])] });

        expect(screen.queryByText(/so far/)).not.toBeInTheDocument();
    });

    it('shows the adaptation note in full above the strip', () => {
        renderWeek({
            focus: {
                headline: 'Holding the line.',
                detail: 'Volume stays put this week.',
            },
        });

        const note = screen.getByText('Holding the line.');
        expect(screen.getByText('Volume stays put this week.')).toBeVisible();
        expect(
            note.compareDocumentPosition(screen.getByRole('tablist')) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });

    it("lists a dropped session in the week's changes and opens its day with the bring-back", () => {
        renderWeek({
            focus: {
                headline: 'one less quality session',
                detail: 'you ran last week harder than it was written.',
            },
            days: WEEK.map((d, i) =>
                i === 3
                    ? {
                          ...d,
                          session_type: 'easy',
                          dropped_from: {
                              session_type: 'tempo',
                              time_trial: false,
                          },
                          override: {
                              kind: 'weekly_drop',
                              state: 'offered',
                              label: "bring back thursday's tempo",
                              reason: 'one less quality session.',
                          },
                      }
                    : d,
            ),
        });

        const change = screen.getByRole('button', {
            name: /thu.*tempo.*easy.*can bring back/i,
        });
        fireEvent.click(change);

        const panel = screen.getByRole('tabpanel');
        expect(panel).toHaveTextContent(/in place of your tempo\./);
        expect(
            within(panel).getByRole('button', {
                name: "bring back thursday's tempo",
            }),
        ).toBeVisible();
    });

    it('names the rule that locks a dropped session, in the list and on its day', () => {
        renderWeek({
            days: WEEK.map((d, i) =>
                i === 3
                    ? {
                          ...d,
                          session_type: 'easy',
                          dropped_from: {
                              session_type: 'tempo',
                              time_trial: false,
                          },
                          override: {
                              kind: 'weekly_drop',
                              state: 'locked',
                              blocker: '2 weeks before race week',
                              reason: 'one less quality session. the weeks closest to a race stay as the plan set them.',
                          },
                      }
                    : d,
            ),
        });

        fireEvent.click(
            screen.getByRole('button', {
                name: /thu.*tempo.*easy.*can't bring back.*2 weeks before race week/i,
            }),
        );

        expect(screen.getByRole('tabpanel')).toHaveTextContent(
            "can't bring back: 2 weeks before race week",
        );
    });

    it("shows the run's asked and ran result and its activity link", () => {
        renderWeek({ focusDay: '2026-06-15' });

        const panel = screen.getByRole('tabpanel');
        expect(panel).toHaveTextContent(/asked 6 km/);
        expect(panel).toHaveTextContent(/ran 6 km/);
        expect(
            within(panel).getByRole('link', { name: /view activity/i }),
        ).toHaveAttribute('href', '/activities/91');
    });

    it('skips the selected session through the caller', () => {
        const { onSkip } = renderWeek();
        fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^skip$/i }));

        expect(onSkip).toHaveBeenCalledWith(WEEK[3]);
    });

    it('restores the selected skipped session through the caller', () => {
        const skipped = {
            ...defined(WEEK[3]),
            skipped: true,
            pinned: true,
            actions: { move: true, skip: false, restore: true },
        };
        const { onUnskip } = renderWeek({
            days: WEEK.map((day) => (day.id === skipped.id ? skipped : day)),
        });
        fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));
        fireEvent.click(screen.getByRole('button', { name: 'restore' }));

        expect(onUnskip).toHaveBeenCalledWith(skipped);
    });

    it('moves the selected session onto one of its move targets', () => {
        const { onMove } = renderWeek();
        fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));

        expect(screen.getByRole('button', { name: 'Wed' })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Fri' }));

        expect(onMove).toHaveBeenCalledWith(
            WEEK[3],
            '2026-06-19',
            expect.any(Function),
        );
    });

    it('selects the day a session moved to once the move lands', () => {
        const onMove = vi.fn((_day, _toDate, onMoved: () => void) => onMoved());
        renderWeek({ onMove });
        fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
        fireEvent.click(screen.getByRole('button', { name: 'Fri' }));

        expect(screen.getByRole('tab', { name: /^Fri/ })).toHaveAttribute(
            'aria-selected',
            'true',
        );
    });

    it('leaves the selection where it was until the move lands', () => {
        renderWeek();
        fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
        fireEvent.click(screen.getByRole('button', { name: 'Fri' }));

        expect(screen.getByRole('tab', { name: /^Thu/ })).toHaveAttribute(
            'aria-selected',
            'true',
        );
    });

    it('keeps the selected day when its day row is replaced by an edited one', () => {
        const { rerender } = renderWeek();
        fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));
        rerender({
            days: WEEK.map((day) =>
                day.id === WEEK[3]?.id ? { ...day, skipped: true } : day,
            ),
        });

        expect(screen.getByRole('tab', { name: /^Thu/ })).toHaveAttribute(
            'aria-selected',
            'true',
        );
    });

    it('offers the flag on the selected day', () => {
        renderWeek();

        expect(
            within(screen.getByRole('tabpanel')).getByRole('button', {
                name: /flag this day/i,
            }),
        ).toBeInTheDocument();
    });

    describe('recording the recommendation shown', () => {
        function showPanels() {
            vi.stubGlobal(
                'IntersectionObserver',
                class {
                    constructor(
                        private callback: IntersectionObserverCallback,
                    ) {}
                    observe() {
                        this.callback(
                            [
                                {
                                    isIntersecting: true,
                                } as IntersectionObserverEntry,
                            ],
                            this as unknown as IntersectionObserver,
                        );
                    }
                    disconnect() {}
                },
            );
        }

        afterEach(() => {
            vi.unstubAllGlobals();
            vi.clearAllMocks();
        });

        it('records the token a day arrived with without fetching one', () => {
            showPanels();
            renderWeek({
                days: WEEK.map((d) =>
                    d.date === TODAY
                        ? { ...d, recommendation_token: 'today-token' }
                        : d,
                ),
            });

            expect(getJson).not.toHaveBeenCalled();
            expect(postJson).toHaveBeenCalledExactlyOnceWith(
                '/plan/recommendations/shown',
                expect.objectContaining({ token: 'today-token' }),
            );
        });

        it("fetches a picked day's token and records that", async () => {
            showPanels();
            vi.mocked(getJson).mockResolvedValue({
                ok: true,
                json: () => Promise.resolve({ token: 'thu-token' }),
            } as Response);
            renderWeek();

            fireEvent.click(screen.getByRole('tab', { name: /^Thu/ }));

            await waitFor(() =>
                expect(postJson).toHaveBeenCalledWith(
                    '/plan/recommendations/shown',
                    expect.objectContaining({ token: 'thu-token' }),
                ),
            );
            expect(getJson).toHaveBeenLastCalledWith(
                '/plan/days/2026-06-18/recommendation',
            );
            // eslint-disable-next-line @typescript-eslint/require-await -- async act flushes the effects and promises the callback queues
            await act(async () => undefined);
        });
    });

    it('draws neither strip nor panel for a week with no days', () => {
        renderWeek({ days: [] });

        expect(screen.queryByRole('tablist')).not.toBeInTheDocument();
        expect(screen.queryByRole('tabpanel')).not.toBeInTheDocument();
    });
});

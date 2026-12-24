import type { ComponentProps } from 'react';

import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { EditablePlanDay, PlanWeek, SeasonSummaryWeek } from '@/lib/plan';

import { showToast } from '@/hooks/useToast';
import {
    clearNavigationMemory,
    rememberPlanSelectedDay,
} from '@/lib/navigationMemory';
import { defined } from '@/test/defined';
import { setMockPage } from '@/test/setup';

import Plan from './Plan';

vi.mock('@/hooks/useToast', () => ({ showToast: vi.fn() }));

function settlePatch(
    outcome: 'onSuccess' | 'onError',
    info: string | null = null,
) {
    vi.mocked(router.patch).mockImplementationOnce((_url, _data, options) => {
        options?.[outcome]?.({
            props: { flash: { success: null, error: null, info } },
        } as never);
    });
}

const raceCardRenders = vi.hoisted(() => vi.fn());
vi.mock('@/components/plan/PlanRaceCard', async (importOriginal) => {
    const original =
        await importOriginal<typeof import('@/components/plan/PlanRaceCard')>();

    return {
        ...original,
        default: (props: ComponentProps<typeof original.default>) => {
            raceCardRenders();

            return original.default(props);
        },
    };
});

const DISCLAIMER_LINE =
    'temari plans from your runs, not a check-up. if something hurts, rest and see a pro.';

function day(overrides: Partial<EditablePlanDay> = {}): EditablePlanDay {
    return {
        id: 1,
        date: '2026-06-18',
        phase: 'base',
        session_type: 'tempo',
        segments: [
            {
                key: 'main',
                minutes: 30,
                zone: 'Z4',
                pace_label: 'threshold',
                km: 5.2,
                pace_sec_per_km: 300,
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
        actions: { move: false, skip: false, restore: false },
        move_targets: [],
        move_warnings: {},
        made_up_on: null,
        pending_drop: null,
        ...overrides,
    };
}

function summaryWeek(
    overrides: Partial<SeasonSummaryWeek> = {},
): SeasonSummaryWeek {
    return {
        week_start: '2026-06-15',
        phase: 'base',
        zone: 'block',
        type: 'current',
        planned_km: 34,
        actual_km: 20,
        sessions: 5,
        adherence_pct: null,
        ...overrides,
    };
}

const BASE_PROPS: ComponentProps<typeof Plan> = {
    race: null,
    raceCard: null,
    sessionsPerWeek: 5,
    weeks: [
        {
            week_start: '2026-06-15',
            phase: 'base',
            type: 'current',
            hard_budget: null,
            days: [
                day({
                    id: 1,
                    date: '2026-06-18',
                    actions: { move: true, skip: true, restore: false },
                    move_targets: ['2026-06-19'],
                }),
                day({
                    id: 2,
                    date: '2026-06-19',
                    session_type: 'rest',
                    segments: [],
                    distance_km: 0,
                }),
            ],
        },
    ],
    season: {
        starts_at: '2026-06-15',
        ends_at: '2026-09-04',
        week_index: 1,
        total_weeks: 12,
        under_ready_line: null,
        goals: [],
    },
    seasonSummary: [summaryWeek()],
    seasonAdherencePct: 82,
    adaptation: null,
    disclaimerLine: DISCLAIMER_LINE,
};

function renderPlan(overrides: Partial<ComponentProps<typeof Plan>> = {}) {
    return render(<Plan {...BASE_PROPS} {...overrides} />);
}

describe('Plan', () => {
    beforeEach(() => {
        setMockPage({ today: '2026-06-17' }, '/plan', 'Plan');
    });

    afterEach(() => {
        vi.useRealTimers();
        window.history.replaceState({}, '', '/plan');
        clearNavigationMemory();
    });

    it('titles the page with exactly one h1', () => {
        renderPlan();

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('leaves the AI pause banner out, since the page renders no narration', () => {
        setMockPage({ today: '2026-06-17', aiPaused: true }, '/plan', 'Plan');

        renderPlan();

        expect(
            screen.queryByText(/catching our breath/),
        ).not.toBeInTheDocument();
    });

    it("takes a day's actions from the server whatever the device clock reads", () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date(2026, 5, 19, 0, 30));

        renderPlan();

        expect(
            screen.getByRole('button', { name: /^skip$/i }),
        ).toBeInTheDocument();
    });

    it('names the page for a screen reader, and offers a race when none is set', () => {
        renderPlan();

        expect(screen.queryByText('Plan')).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'plan',
        );
        expect(screen.getByText('5 sessions a week')).toBeInTheDocument();
        expect(screen.queryByText(/no race set/i)).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: /set a race/i }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: '+ add a race' }),
        ).toHaveAttribute('href', '/race');
    });

    it('paints the weeks, season and adaptation from the first response with no skeleton', () => {
        const { container } = renderPlan();

        expect(
            screen.getByRole('button', { name: /^season weeks/ }),
        ).toBeInTheDocument();
        expect(screen.getByRole('tablist')).toBeInTheDocument();
        expect(container.querySelectorAll('.skeleton')).toHaveLength(0);
    });

    it('quietly keeps the current plan visible while zone recalibration is pending', () => {
        renderPlan({
            planRecalibration: {
                pending: true,
                started_at: '2026-06-17T08:00:00+07:00',
                completed_at: null,
            },
        });

        expect(screen.getByRole('status')).toHaveTextContent(
            'rechecking your plan',
        );
        expect(screen.getByRole('status')).toHaveTextContent(
            'the current plan stays in place',
        );
        expect(screen.getByRole('tablist')).toBeInTheDocument();
    });

    it('leaves the race name, date and countdown to the race card once one is set', () => {
        renderPlan({
            race: { race_date: '2026-10-12', name: 'Jakarta Half' },
        });

        expect(screen.getByText('5 sessions a week')).toBeInTheDocument();
        expect(screen.queryByText(/jakarta half/i)).not.toBeInTheDocument();
        expect(screen.queryByText(/race in \d/)).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: /race goal/i }),
        ).not.toBeInTheDocument();
    });

    it('leads the season card with the race, with the supported time once it loads', () => {
        const raceCard = {
            state: 'ahead' as const,
            race_id: 3,
            race_date: '2026-10-12',
            distance_m: 21_097,
            goal_time_sec: 7_200,
            name: 'Jakarta Half',
            days_to_race: 117,
            finish_time_sec: null,
        };
        const { rerender } = renderPlan({
            race: { race_date: '2026-10-12', name: 'Jakarta Half' },
            raceCard,
        });

        const card = screen.getByRole('link', { name: /jakarta half/i });
        expect(card).toHaveAttribute('href', '/race');
        expect(card).not.toHaveTextContent('supported');
        expect(
            card.compareDocumentPosition(screen.getByText(/week 1 of 12/)),
        ).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
        expect(
            screen.queryByRole('link', { name: '+ add a race' }),
        ).not.toBeInTheDocument();

        rerender(
            <Plan
                {...BASE_PROPS}
                race={{ race_date: '2026-10-12', name: 'Jakarta Half' }}
                raceCard={raceCard}
                raceSupportedTimeSec={7_450}
            />,
        );
        expect(
            screen.getByRole('link', { name: /jakarta half/i }),
        ).toHaveTextContent('goal 2:00:00 · supported 2:04:10');
    });

    it('carries no schedule / race-goal tab switch', () => {
        renderPlan();

        expect(
            screen.queryByRole('link', { name: /schedule/i }),
        ).not.toBeInTheDocument();
    });

    it('places the season under the week, with every week behind one tap', () => {
        renderPlan();

        expect(
            screen.getByText(/week 1 of 12.*82% adherence/),
        ).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: /^season weeks/ }));
        expect(
            screen.getByRole('list', { name: 'season weeks' }),
        ).toBeInTheDocument();
    });

    it('uses the same page width as every other page on desktop', () => {
        const { container } = renderPlan();

        expect(container.querySelector('.reveal')).toHaveClass(
            'min-[1280px]:max-w-column-wide',
        );
    });

    it('lays the current week out as a day strip over the first session still to run', () => {
        renderPlan();

        expect(screen.queryByText('Volume this week')).not.toBeInTheDocument();
        expect(
            screen.getByRole('tab', { name: 'Thu, 8.0 km, tempo' }),
        ).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByRole('tab', { name: 'Fri, rest' })).toHaveAttribute(
            'aria-selected',
            'false',
        );
        expect(screen.getByRole('tabpanel')).toHaveTextContent(/tempo/);
    });

    it('opens the day the home week card asked for when it is in this week', () => {
        window.history.replaceState({}, '', '/plan?day=2026-06-19');

        renderPlan();

        expect(screen.getByRole('tab', { name: 'Fri, rest' })).toHaveAttribute(
            'aria-selected',
            'true',
        );
    });

    it('restores the selected day saved in this tab session', () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;
        rememberPlanSelectedDay('2026-06-19');

        renderPlan();

        expect(screen.getByRole('tab', { name: 'Fri, rest' })).toHaveAttribute(
            'aria-selected',
            'true',
        );
        expect(scrollIntoView).not.toHaveBeenCalled();
    });

    describe('with safety advice on today', () => {
        const advice = 'rest is the advice after the pain you reported.';
        const advised = () =>
            renderPlan({
                weeks: BASE_PROPS.weeks.map((week) => ({
                    ...week,
                    days: [
                        day({ id: 3, date: '2026-06-17', advice_note: advice }),
                        ...week.days,
                    ],
                })),
            });

        it('opens on today over a day picked earlier in the tab', () => {
            rememberPlanSelectedDay('2026-06-19');

            advised();

            expect(screen.getByRole('tabpanel')).toHaveTextContent(advice);
        });

        it('still opens the day a link asked for', () => {
            window.history.replaceState({}, '', '/plan?day=2026-06-19');

            advised();

            expect(screen.getByRole('tabpanel')).toHaveTextContent(
                'Fri, jun 19',
            );
        });
    });

    it('opens the asked-for day at the top, with nothing to scroll to', () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;
        window.history.replaceState({}, '', '/plan?day=2026-06-19');

        renderPlan();

        expect(screen.getByRole('tabpanel')).toHaveTextContent('Fri, jun 19');
        expect(scrollIntoView).not.toHaveBeenCalled();
    });

    it('reads as usual when the day asked for is not a date', () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;
        window.history.replaceState({}, '', '/plan?day=yesterday');

        renderPlan();

        expect(screen.getByRole('tablist')).toBeInTheDocument();
        expect(scrollIntoView).not.toHaveBeenCalled();
    });

    it('regenerates the plan once the replan is confirmed', async () => {
        renderPlan();
        fireEvent.click(screen.getByRole('button', { name: /regenerate/i }));
        fireEvent.click(await screen.findByRole('button', { name: 'replan' }));

        expect(router.post).toHaveBeenCalledWith(
            '/plan/regenerate',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('counts down instead of offering regenerate during the cooldown', () => {
        renderPlan({ regenerateCooldownSeconds: 3600 });

        const button = screen.getByRole('button', { name: /next in/i });
        expect(button).toBeDisabled();
    });

    it('ticks the cooldown without re-rendering the rest of the page', () => {
        vi.useFakeTimers();
        try {
            renderPlan({ regenerateCooldownSeconds: 3600 });
            const rendersBefore = raceCardRenders.mock.calls.length;

            act(() => {
                vi.advanceTimersByTime(3000);
            });

            expect(
                screen.getByRole('button', { name: /next in 59:57/i }),
            ).toBeInTheDocument();
            expect(raceCardRenders).toHaveBeenCalledTimes(rendersBefore);
        } finally {
            vi.useRealTimers();
        }
    });

    it('skips a session through the sessions endpoint', () => {
        renderPlan();
        fireEvent.click(screen.getByRole('button', { name: /^skip$/i }));

        expect(router.patch).toHaveBeenCalledWith(
            '/plan/sessions/1',
            { skipped: true },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('restores a skipped session and returns it to the generator', () => {
        renderPlan({
            weeks: [
                {
                    ...defined(BASE_PROPS.weeks[0]),
                    days: [
                        day({
                            skipped: true,
                            pinned: true,
                            actions: {
                                move: false,
                                skip: false,
                                restore: true,
                            },
                        }),
                    ],
                },
            ],
        });

        fireEvent.click(screen.getByRole('button', { name: 'restore' }));

        expect(router.patch).toHaveBeenCalledWith(
            '/plan/sessions/1',
            { skipped: false, pinned: false },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('moves a session onto the day picked from the weekday grid', () => {
        renderPlan();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
        fireEvent.click(screen.getByRole('button', { name: 'Fri' }));

        expect(router.patch).toHaveBeenCalledWith(
            '/plan/sessions/1',
            { date: '2026-06-19' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    describe('writes', () => {
        type Optimistic = (props: unknown) => { weeks: PlanWeek[] };
        const patchOptions = () =>
            vi.mocked(router).patch.mock.calls.at(-1)?.[2] as NonNullable<
                Parameters<typeof router.patch>[2]
            >;
        const optimistic = () => patchOptions().optimistic as Optimistic;
        const skippedWeeks = (): PlanWeek[] => [
            {
                ...defined(BASE_PROPS.weeks[0]),
                days: [
                    day({
                        skipped: true,
                        pinned: true,
                        actions: { move: false, skip: false, restore: true },
                    }),
                ],
            },
        ];
        const skip = () => {
            fireEvent.click(screen.getByRole('button', { name: /^skip$/i }));
        };
        const move = () => {
            fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
            fireEvent.click(screen.getByRole('button', { name: 'Fri' }));
        };

        it.each([
            ['skip', skip],
            ['move', move],
        ])('refreshes the plan props in place on a %s', (_a, act) => {
            renderPlan();
            act();

            expect(patchOptions().only).toEqual([
                'weeks',
                'seasonSummary',
                'forecast',
                'longestRun',
                'seasonAdherencePct',
                'adaptation',
                'weekSize',
                'flash',
            ]);
        });

        it('flips the day to skipped before the server answers a skip', () => {
            renderPlan();
            skip();

            const days = optimistic()({ weeks: BASE_PROPS.weeks }).weeks[0]
                ?.days;

            expect(days?.[0]).toMatchObject({
                id: 1,
                skipped: true,
                actions: { skip: false, restore: true },
            });
            expect(days?.[1]).toEqual(BASE_PROPS.weeks[0]!.days[1]);
        });

        it('flips the day back to planned before the server answers a restore', () => {
            renderPlan({ weeks: skippedWeeks() });
            fireEvent.click(screen.getByRole('button', { name: 'restore' }));

            expect(
                optimistic()({ weeks: skippedWeeks() }).weeks[0]?.days[0],
            ).toMatchObject({
                skipped: false,
                pinned: false,
                actions: { skip: true, restore: false },
            });
        });

        it('waits for the server on a move', () => {
            renderPlan();
            move();

            expect(patchOptions().optimistic).toBeUndefined();
        });
    });

    describe('selection', () => {
        const selectedTab = () =>
            screen
                .getByRole('tab', { selected: true })
                .getAttribute('aria-label');

        it('keeps the picked day when the plan props are refreshed', () => {
            const { rerender } = renderPlan();
            fireEvent.click(screen.getByRole('tab', { name: /^Fri/ }));

            rerender(<Plan {...BASE_PROPS} weeks={[...BASE_PROPS.weeks]} />);

            expect(selectedTab()).toMatch(/^Fri/);
        });

        it('selects the day a session moved to once the move lands', () => {
            settlePatch('onSuccess');
            renderPlan();
            fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
            fireEvent.click(screen.getByRole('button', { name: 'Fri' }));

            expect(selectedTab()).toMatch(/^Fri/);
        });
    });

    describe('toasts', () => {
        const skippedWeek = () => ({
            weeks: [
                {
                    ...defined(BASE_PROPS.weeks[0]),
                    days: [
                        day({
                            skipped: true,
                            actions: {
                                move: false,
                                skip: false,
                                restore: true,
                            },
                        }),
                    ],
                },
            ],
        });

        beforeEach(() => {
            vi.mocked(showToast).mockClear();
        });

        it('names the weekday a session moved to once the move lands', () => {
            settlePatch('onSuccess');
            renderPlan();
            fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
            fireEvent.click(screen.getByRole('button', { name: 'Fri' }));

            expect(showToast).toHaveBeenCalledExactlyOnceWith('moved to Fri');
        });

        it('says skipped once the skip lands', () => {
            settlePatch('onSuccess');
            renderPlan();
            fireEvent.click(screen.getByRole('button', { name: /^skip$/i }));

            expect(showToast).toHaveBeenCalledExactlyOnceWith('skipped');
        });

        it('says restored once the restore lands', () => {
            settlePatch('onSuccess');
            renderPlan(skippedWeek());
            fireEvent.click(screen.getByRole('button', { name: 'restore' }));

            expect(showToast).toHaveBeenCalledExactlyOnceWith('restored');
        });

        const actions: [string, () => void][] = [
            [
                'move',
                () => {
                    renderPlan();
                    fireEvent.click(
                        screen.getByRole('button', { name: /^move$/i }),
                    );
                    fireEvent.click(
                        screen.getByRole('button', { name: 'Fri' }),
                    );
                },
            ],
            [
                'skip',
                () => {
                    renderPlan();
                    fireEvent.click(
                        screen.getByRole('button', { name: /^skip$/i }),
                    );
                },
            ],
            [
                'restore',
                () => {
                    renderPlan(skippedWeek());
                    fireEvent.click(
                        screen.getByRole('button', { name: 'restore' }),
                    );
                },
            ],
        ];

        it.each([
            ['move', "couldn't move, try again"],
            ['skip', "couldn't skip, try again"],
            ['restore', "couldn't restore, try again"],
        ])('says the %s failed when the server refuses it', (action, toast) => {
            settlePatch('onError');
            actions.find(([name]) => name === action)?.[1]();

            expect(showToast).toHaveBeenCalledExactlyOnceWith(toast);
        });

        it.each(['onHttpException', 'onNetworkError'] as const)(
            'says the skip failed on %s and suppresses the error page',
            (callback) => {
                let result: unknown;
                vi.mocked(router.patch).mockImplementationOnce(
                    (_url, _data, options) => {
                        result = options?.[callback]?.(undefined as never);
                    },
                );
                renderPlan();
                fireEvent.click(
                    screen.getByRole('button', { name: /^skip$/i }),
                );

                expect(showToast).toHaveBeenCalledExactlyOnceWith(
                    "couldn't skip, try again",
                );
                expect(result).toBe(false);
            },
        );

        it.each(actions)(
            'shows no toast when the %s comes back as a flashed refusal',
            (_action, perform) => {
                settlePatch(
                    'onSuccess',
                    'The plan is updating right now. Reload and try your edit again.',
                );
                perform();

                expect(router.patch).toHaveBeenCalled();
                expect(showToast).not.toHaveBeenCalled();
            },
        );
    });

    it('loads a week behind the loaded window on a partial reload and opens it', async () => {
        vi.mocked(router.reload).mockImplementationOnce((options) => {
            options?.onSuccess?.({
                props: {
                    pastWeek: {
                        week_start: '2026-06-01',
                        phase: 'base',
                        type: 'history',
                        hard_budget: null,
                        days: [day({ id: 9, date: '2026-06-02' })],
                    },
                },
            } as never);
        });
        renderPlan({
            seasonSummary: [
                summaryWeek({ week_start: '2026-06-01', type: 'history' }),
                summaryWeek(),
            ],
        });

        fireEvent.click(screen.getByRole('button', { name: /^season weeks/ }));
        fireEvent.click(screen.getByRole('button', { name: /Week 1/ }));

        expect(router.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['pastWeek'],
                data: { week: '2026-06-01' },
                preserveUrl: true,
            }),
        );
        expect(
            await screen.findByRole('region', { name: 'week 1' }),
        ).toBeInTheDocument();
    });

    it('offers no Pin, Block or Delete action anywhere', () => {
        renderPlan();

        expect(screen.queryByRole('button', { name: /^pin$/i })).toBeNull();
        expect(screen.queryByRole('button', { name: /^block$/i })).toBeNull();
        expect(screen.queryByRole('button', { name: /delete/i })).toBeNull();
    });

    it('draws no season-goal tier module', () => {
        renderPlan();

        expect(screen.queryByText(/badge board/i)).toBeNull();
        expect(screen.queryByText(/season track/i)).toBeNull();
    });

    it('falls back to the empty state before a plan exists', () => {
        renderPlan({ weeks: [] });

        expect(screen.getByText(/^no plan yet/)).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'regenerate' }),
        ).toBeInTheDocument();
        expect(screen.queryByText(/^week 1 of 12/)).toBeNull();
    });

    it('still offers to add a race before a plan exists', () => {
        renderPlan({ weeks: [] });

        expect(
            screen.getByRole('link', { name: '+ add a race' }),
        ).toHaveAttribute('href', '/race');
    });

    it('offers to add a race before a plan exists after a recorded result, which only the season card states', () => {
        renderPlan({
            weeks: [],
            raceCard: {
                state: 'result_recorded',
                race_id: 3,
                race_date: '2026-06-14',
                distance_m: 10_000,
                goal_time_sec: 3_600,
                name: null,
                days_to_race: null,
                finish_time_sec: 3_521,
            },
        });

        expect(
            screen.getByRole('link', { name: '+ add a race' }),
        ).toHaveAttribute('href', '/race');
    });

    it('keeps the training disclaimer as a one-line footer with its legal link', () => {
        renderPlan();

        expect(screen.getByRole('contentinfo')).toHaveTextContent(
            DISCLAIMER_LINE,
        );
        expect(
            screen.getByRole('link', { name: /the full disclaimer/i }),
        ).toHaveAttribute('href', '/training-disclaimer');
        expect(
            screen.getByRole('link', { name: /the full disclaimer/i }),
        ).toHaveClass('hit-area');
    });

    it.each([
        [true, 1],
        [false, 0],
    ])(
        "shows the plan's note on the week only when it changed something: %s",
        (changed, shown) => {
            renderPlan({
                adaptation: {
                    reason: 'steady',
                    headline: 'on plan, nothing to change',
                    detail: 'keep going.',
                    deload: false,
                    changed,
                },
            });
            fireEvent.click(
                screen.getByRole('button', { name: 'why this week' }),
            );

            expect(
                screen.queryAllByText('on plan, nothing to change'),
            ).toHaveLength(shown);
        },
    );
});

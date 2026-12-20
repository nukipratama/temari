import { render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';

import type {
    BriefingResult,
    PastYouComparison,
    PastYouTrend,
    WeekPlan,
    WeeklySnapshot,
} from '@/types/inertia';

import { defined } from '@/test/defined';
import { makeUser, setMockPage } from '@/test/setup';

import Home from './Home';

const briefing: BriefingResult = {
    firstRead: false,
    mascotVoice: {
        id: 4,
        status: 'done',
        content: 'Easy 6k.\n\nLegs are asking for it, keep it under 6:00.',
        title: null,
        type: 'briefing_mascot_voice',
        subject_type: 'briefing_user_day',
        subject_id: 1,
        discriminator: '2026-06-12',
    },
    mood: 'blazing',
};

const snapshot: WeeklySnapshot = {
    id: 1,
    user_id: 1,
    week_ending: '2026-06-14',
    runs: 4,
    distance_km: 35.5,
    weekly_trimp: 280,
    ctl_42d: 42,
    atl_7d: 44.5,
    form: -2.5,
    form_status: 'optimal',
    avg_decoupling: 3.2,
    avg_decoupling_v2: 3.2,
    monotony: 1.4,
    strain: 392,
};

const pair: PastYouComparison = {
    direction: 'better',
    metric: 'pace',
    pace_relation: 'faster',
    days_apart: 90,
    similarity: 0.9,
    pace_delta_sec: 12,
    hr_delta_bpm: -6,
    current: {
        activity_id: 2,
        date: '2026-06-12',
        km: 8.2,
        pace_sec_per_km: 420,
        average_heartrate: 152,
        elevation_gain_m: 40,
        ingest_state: 'summary',
        effort: null,
    },
    past: {
        activity_id: 102,
        date: '2026-03-14',
        km: 8.2,
        pace_sec_per_km: 432,
        average_heartrate: 158,
        elevation_gain_m: 40,
        ingest_state: 'summary',
        effort: null,
    },
};

function trend(overrides: Partial<PastYouTrend> = {}): PastYouTrend {
    return {
        verdict: 'improving',
        window_days: 42,
        comparison_count: 2,
        comparisons: [
            pair,
            { ...pair, current: { ...pair.current, activity_id: 3 } },
        ],
        mean_pace_delta_sec: 10,
        mean_hr_delta_bpm: -5,
        fitness_delta_ctl: 2.4,
        pace_consistency_now: null,
        pace_consistency_then: null,
        verdict_metric: 'pace',
        pace_relation: 'faster',
        hr_relation: 'lower',
        ...overrides,
    };
}

function renderHome(
    pastYouTrend: PastYouTrend | null = trend(),
    weekPlan: WeekPlan | null = null,
) {
    return render(
        <Home
            briefing={briefing}
            snapshot={snapshot}
            hasRuns
            pastYouTrend={pastYouTrend}
            weekPlan={weekPlan}
        />,
    );
}

const weekPlan: WeekPlan = {
    sessions_this_week: 5,
    phase: 'build',
    planned_km_this_week: 32,
    planned_km_eased_from: null,
    credited_this_week: 2,
    extra_this_week: 0,
    hard_budget: null,
    hard_bookings: [],
    days: [
        {
            id: 1,
            date: '2026-06-08',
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
            status: 'done',
            compliance_score: 100,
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
        },
    ],
};

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
    });
});

describe('Home', () => {
    it('shows the AI pause banner while generation is paused', () => {
        setMockPage({ auth: { user: makeUser() }, aiPaused: true });
        renderHome();

        expect(screen.getByText(/catching her breath/)).toBeInTheDocument();
    });

    it("leads with today, then the week's plan, retrospective last", () => {
        const { container } = renderHome(trend(), weekPlan);

        const order = [
            screen.getByText('Easy 6k.'),
            screen.getByText("This week's plan"),
            screen.getByText("you're faster than you were in march."),
        ];

        order.forEach((node, i) => {
            expect(container).toContainElement(node);
            const next = order[i + 1];
            if (next) {
                expect(
                    node.compareDocumentPosition(next) &
                        Node.DOCUMENT_POSITION_FOLLOWING,
                ).toBeTruthy();
            }
        });
    });

    it('asks about a passed race with no outcome yet, and stays quiet otherwise', () => {
        const { rerender } = renderHome();
        expect(screen.queryByText(/^how did /)).not.toBeInTheDocument();

        rerender(
            <Home
                briefing={briefing}
                snapshot={snapshot}
                hasRuns
                pastYouTrend={trend()}
                weekPlan={null}
                pendingRaceOutcome={{
                    id: 9,
                    name: 'Bandung Half',
                    race_date: '2026-10-04',
                }}
            />,
        );
        expect(
            screen.getByText('how did Bandung Half go?'),
        ).toBeInTheDocument();
    });

    it('asks once about a time trial waiting on its answer, and stays quiet otherwise', () => {
        const { rerender } = renderHome();
        expect(
            screen.queryByText(/your all-out trial\?$/),
        ).not.toBeInTheDocument();

        rerender(
            <Home
                briefing={briefing}
                snapshot={snapshot}
                hasRuns
                pastYouTrend={trend()}
                weekPlan={null}
                pendingTimeTrial={{
                    id: 12,
                    date: '2026-10-06',
                    distance_m: 5_000,
                }}
            />,
        );
        expect(
            screen.getByText("was Tuesday's 5K your all-out trial?"),
        ).toBeInTheDocument();
    });

    it("draws the prototype's no-plan card when the backend shipped no plan", () => {
        renderHome(trend(), null);

        expect(screen.queryByText("This week's plan")).not.toBeInTheDocument();
        expect(screen.getByText('no plan yet.')).toBeInTheDocument();
    });

    it('shows the evidence the verdict was computed from', () => {
        renderHome();

        expect(screen.getAllByText('8.2 km vs mar 14')).toHaveLength(2);
        expect(screen.getAllByText('-12 s/km')).toHaveLength(2);
    });

    it('renders the plateaued verdict', () => {
        renderHome(trend({ verdict: 'plateaued', mean_pace_delta_sec: 0.4 }));

        expect(
            screen.getByText("you're holding where you were in march."),
        ).toBeInTheDocument();
    });

    it('renders the slipped verdict', () => {
        renderHome(
            trend({
                verdict: 'slipped',
                mean_pace_delta_sec: -9,
                comparisons: [
                    { ...pair, direction: 'worse', pace_delta_sec: -10 },
                ],
                comparison_count: 1,
            }),
        );

        expect(
            screen.getByText("you've slipped since march."),
        ).toBeInTheDocument();
        expect(screen.getByText('+10 s/km')).toBeInTheDocument();
    });

    it('renders the not-enough-history state as an empty state, not a verdict', () => {
        renderHome(
            trend({
                verdict: 'not_enough_history',
                comparison_count: 0,
                comparisons: [],
                mean_pace_delta_sec: null,
                mean_hr_delta_bpm: null,
            }),
        );

        expect(
            screen.getByText('nothing to measure this against yet.'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText(/faster than you were/),
        ).not.toBeInTheDocument();
    });

    it("renders Temari's read on today", () => {
        renderHome();

        expect(screen.getByText('Easy 6k.')).toBeInTheDocument();
        expect(
            screen.getByText('Legs are asking for it, keep it under 6:00.'),
        ).toBeInTheDocument();
    });

    it("folds the week's own numbers into the plan card, deep stats gone to Trends", async () => {
        renderHome(trend(), weekPlan);

        await waitFor(() => {
            expect(
                screen.getByText('35.5', { selector: '.text-stat' }),
            ).toBeInTheDocument();
            expect(screen.getByText('/ 32.0 km')).toBeInTheDocument();
        });
        expect(screen.getByText('280')).toBeInTheDocument();
        expect(screen.queryByText('Pumped')).not.toBeInTheDocument();
        expect(screen.queryByText(/^Last run · /)).not.toBeInTheDocument();
    });

    it('keeps the week numbers visible on the no-plan card', () => {
        renderHome(trend(), null);

        expect(
            screen.getByText('this week · 35.5 km · 280 trimp'),
        ).toBeInTheDocument();
    });

    it('titles the page with one visually hidden h1 on both the run and the empty branch', () => {
        const { unmount } = renderHome();
        const heading = screen.getByRole('heading', { level: 1 });
        expect(heading).toHaveTextContent('today');
        expect(heading).toHaveClass('sr-only');
        unmount();

        render(
            <Home
                briefing={briefing}
                snapshot={snapshot}
                hasRuns={false}
                pastYouTrend={trend()}
            />,
        );
        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('omits the verdict block entirely when the backend shipped no trend', () => {
        renderHome(null);

        expect(screen.queryByText(/You vs Past You/)).not.toBeInTheDocument();
        expect(screen.getByText('no plan yet.')).toBeInTheDocument();
    });

    it('shows the no-runs empty state instead of a verdict on a brand new account', () => {
        render(
            <Home
                briefing={briefing}
                snapshot={snapshot}
                hasRuns={false}
                pastYouTrend={trend()}
            />,
        );

        expect(screen.queryByText(/You vs Past You/)).not.toBeInTheDocument();
        expect(screen.queryByText('no plan yet.')).not.toBeInTheDocument();
    });

    it("warns in today's advice slot when the week's hard minutes are nearly gone", () => {
        setMockPage({ auth: { user: makeUser() }, today: '2026-06-08' });

        render(
            <Home
                briefing={briefing}
                snapshot={snapshot}
                hasRuns
                pastYouTrend={trend()}
                weekPlan={{
                    ...weekPlan,
                    days: [
                        {
                            ...defined(weekPlan.days[0]),
                            status: 'planned',
                        },
                    ],
                    hard_budget: {
                        cap_minutes: 60,
                        spent_minutes: 51,
                        booked_minutes: 0,
                        left_minutes: 9,
                    },
                }}
            />,
        );

        expect(
            screen.getByText('9 hard min left this week, so today stays easy.'),
        ).toBeInTheDocument();
    });

    it("passes restDayEasePace through to today's session on a rest day", () => {
        setMockPage({ auth: { user: makeUser() }, today: '2026-06-08' });

        const restDayPlan: WeekPlan = {
            ...weekPlan,
            days: [{ ...defined(weekPlan.days[0]), session_type: 'rest' }],
        };

        render(
            <Home
                briefing={briefing}
                snapshot={snapshot}
                hasRuns
                pastYouTrend={trend()}
                weekPlan={restDayPlan}
                restDayEasePace={{ deltaSecPerKm: 12, direction: 'quicker' }}
            />,
        );

        expect(
            screen.getByText(/your easy runs after a rest day go/),
        ).toBeInTheDocument();
    });

    it("leaves the week's dropped session to the plan page", () => {
        setMockPage({ auth: { user: makeUser() }, today: '2026-06-08' });
        const today = defined(weekPlan.days[0]);
        const offer = {
            kind: 'weekly_drop',
            state: 'offered',
            label: "bring back wednesday's tempo",
            reason: 'one less quality session.',
        } as const;

        renderHome(trend(), {
            ...weekPlan,
            days: [
                today,
                { ...today, id: 3, date: '2026-06-10', override: offer },
            ],
        });

        expect(
            screen.queryByRole('button', {
                name: "bring back wednesday's tempo",
            }),
        ).not.toBeInTheDocument();
    });

    it('renders no effort picker on Today, even when the props name a run', () => {
        const staleProps = {
            effortPrompt: {
                activity_id: 7,
                score: null,
                name: 'Treadmill',
                start_date_local: '2026-06-11T06:00:00',
            },
        };
        render(
            <Home
                briefing={briefing}
                snapshot={snapshot}
                hasRuns
                pastYouTrend={trend()}
                weekPlan={null}
                {...staleProps}
            />,
        );

        expect(screen.queryByRole('slider')).not.toBeInTheDocument();
        expect(screen.queryByText('Gut check')).not.toBeInTheDocument();
    });
});

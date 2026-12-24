import type { ComponentProps } from 'react';

import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';

import type {
    BriefingResult,
    PastYouComparison,
    PastYouTrend,
    StravaSyncState,
    WeekPlan,
} from '@/types/inertia';

import { makeUser, setMockPage } from '@/test/setup';
import {
    makeRestDay,
    makeTempoDay,
    makeWeekPlan,
    TODAY,
    weekSnapshot,
} from '@/test/weekPlan';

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
        discriminator: TODAY,
    },
    mood: 'blazing',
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

function renderHome(props: Partial<ComponentProps<typeof Home>> = {}) {
    return render(
        <Home
            briefing={briefing}
            snapshot={weekSnapshot}
            hasRuns
            pastYouTrend={trend()}
            weekPlan={makeWeekPlan()}
            {...props}
        />,
    );
}

const race_today = {
    name: 'Jakarta Half',
    distance_km: 21.1,
    goal_time_sec: 6_300,
};

interface HeroState {
    state: string;
    weekPlan: WeekPlan | null;
    tone: string;
    figure: string;
    shows: string;
}

const HERO_STATES: HeroState[] = [
    {
        state: 'a day still ahead',
        weekPlan: makeWeekPlan(),
        tone: 'easy',
        figure: '8.0 km',
        shows: 'to run',
    },
    {
        state: 'a tempo day',
        weekPlan: makeWeekPlan(makeTempoDay()),
        tone: 'steady',
        figure: '8.0 km',
        shows: '20 min at 5:00/km',
    },
    {
        state: 'an interval day',
        weekPlan: makeWeekPlan({ session_type: 'interval' }),
        tone: 'hard',
        figure: '8.0 km',
        shows: 'interval day',
    },
    {
        state: 'a run done',
        weekPlan: makeWeekPlan({
            status: 'done',
            prescribed_km: 6,
            actual_km: 6.4,
        }),
        tone: 'easy',
        figure: '6.4 km',
        shows: 'of 6.0 km',
    },
    {
        state: 'a rest day',
        weekPlan: makeWeekPlan(makeRestDay()),
        tone: 'rest',
        figure: 'rest',
        shows: '16.0 of 32.0 km',
    },
    {
        state: 'a race day',
        weekPlan: makeWeekPlan({ session_type: 'race' }, { race_today }),
        tone: 'race',
        figure: '1:45:00',
        shows: 'Jakarta Half',
    },
    {
        state: 'a race run',
        weekPlan: makeWeekPlan(
            { session_type: 'race', actual_km: 21.3 },
            { race_today },
        ),
        tone: 'race',
        figure: '21.3 km',
        shows: 'goal 1:45:00',
    },
    {
        state: 'a session missed yesterday',
        weekPlan: makeWeekPlan({}, { missed_yesterday: '2026-01-06' }),
        tone: 'easy',
        figure: '8.0 km',
        shows: 'move it',
    },
    {
        state: 'a skipped day',
        weekPlan: makeWeekPlan({ skipped: true }),
        tone: 'rest',
        figure: 'rest',
        shows: 'restore',
    },
    {
        state: 'no plan',
        weekPlan: null,
        tone: 'rest',
        figure: '16.0 km',
        shows: 'set up a plan',
    },
];

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
        today: TODAY,
    });
});

describe('Home', () => {
    it.each(HERO_STATES)(
        'opens $state on its own color, figure and facts',
        ({ weekPlan, tone, figure, shows }) => {
            const { container } = renderHome({ weekPlan });
            const hero = container.querySelector('.page-hero > [data-tone]');

            expect(hero).toHaveAttribute('data-tone', tone);
            expect(hero?.querySelector('.type-hero')).toHaveTextContent(figure);
            expect(hero).toContainElement(screen.getByText(shows));
        },
    );

    it.each([
        'disconnected',
        'revoked',
        'syncing',
        'failed',
        'ready',
    ] satisfies StravaSyncState[])(
        'opens on the hero alone before the first run, with Strava %s',
        (state) => {
            setMockPage({
                auth: { user: makeUser() },
                today: TODAY,
                stravaSync: { state, last_synced_at: null },
            });
            const { container } = renderHome({ hasRuns: false });
            const hero = container.querySelector('.page-hero > [data-tone]');

            expect(hero).toHaveAttribute('data-tone', 'rest');
            expect(hero?.querySelector('.type-hero')).toBeNull();
            expect(hero?.querySelector('.type-voice')).not.toBeNull();
            expect(screen.queryByText(/km this week/)).toBeNull();
            expect(screen.queryByText(/better$/)).toBeNull();
        },
    );

    it('leads with the hero, then the week, then you against past you', () => {
        renderHome();

        const order = [
            screen.getByText('Easy 6k.'),
            screen.getByRole('heading', { name: /km this week$/ }),
            screen.getByRole('button', { name: /^2 of 2 better/ }),
        ];

        order.slice(1).forEach((node, i) => {
            expect(
                order[i]!.compareDocumentPosition(node) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ).toBeTruthy();
        });
    });

    it('says each thing once: no tiles, no fixed easy line, no matched runs until asked', () => {
        const purpose =
            "easy means easy. slow enough to talk, that's the whole point.";
        renderHome({ weekPlan: makeWeekPlan({ purpose }) });

        expect(screen.queryByText(/sessions|trimp/i)).toBeNull();
        expect(screen.queryByText('8.2 km vs mar 14')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));
        expect(screen.queryByText(purpose)).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: /^2 of 2 better/ }));
        expect(screen.getAllByText('8.2 km vs mar 14')).toHaveLength(2);
    });

    it('shows the AI pause banner while generation is paused, with and without runs', () => {
        setMockPage({
            auth: { user: makeUser() },
            today: TODAY,
            aiPaused: true,
        });
        const { unmount } = renderHome();
        expect(screen.getByText(/catching our breath/)).toBeInTheDocument();
        unmount();

        renderHome({ hasRuns: false });
        expect(screen.getByText(/catching our breath/)).toBeInTheDocument();
    });

    it('asks about a passed race with no outcome yet, and stays quiet otherwise', () => {
        const { unmount } = renderHome();
        expect(screen.queryByText(/^how did /)).not.toBeInTheDocument();
        unmount();

        renderHome({
            pendingRaceOutcome: {
                id: 9,
                name: 'Bandung Half',
                race_date: '2026-10-04',
            },
        });
        expect(
            screen.getByText('how did Bandung Half go?'),
        ).toBeInTheDocument();
    });

    it('asks once about a time trial waiting on its answer, and stays quiet otherwise', () => {
        const { unmount } = renderHome();
        expect(
            screen.queryByText(/your all-out trial\?$/),
        ).not.toBeInTheDocument();
        unmount();

        renderHome({
            pendingTimeTrial: {
                id: 12,
                date: '2026-10-06',
                distance_m: 5_000,
            },
        });
        expect(
            screen.getByText("was Tuesday's 5K your all-out trial?"),
        ).toBeInTheDocument();
    });

    it('titles the page with one visually hidden h1 with and without runs', () => {
        const { unmount } = renderHome();
        const heading = screen.getByRole('heading', { level: 1 });
        expect(heading).toHaveTextContent('today');
        expect(heading).toHaveClass('sr-only');
        unmount();

        renderHome({ hasRuns: false });
        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('leaves out the week without a plan, and the score without a trend', () => {
        renderHome({ weekPlan: null, pastYouTrend: null });

        expect(
            screen.queryByRole('heading', { name: /km this week$/ }),
        ).toBeNull();
        expect(screen.queryByText(/better/)).toBeNull();
    });

    it("leaves the week's dropped session to the plan page", () => {
        const plan = makeWeekPlan();
        renderHome({
            weekPlan: {
                ...plan,
                days: plan.days.map((day) =>
                    day.date === '2026-01-09'
                        ? {
                              ...day,
                              override: {
                                  kind: 'weekly_drop',
                                  state: 'offered',
                                  label: "bring back wednesday's tempo",
                                  reason: 'one less quality session.',
                              },
                          }
                        : day,
                ),
            },
        });

        expect(
            screen.queryByRole('button', {
                name: "bring back wednesday's tempo",
            }),
        ).not.toBeInTheDocument();
    });
});

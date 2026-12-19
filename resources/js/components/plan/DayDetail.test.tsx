import { router } from '@inertiajs/react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { EditablePlanDay } from '@/lib/plan';

import { TEN_K_PACING } from '@/components/catalogue/fixtures';
import { defined } from '@/test/defined';

import DayDetail, { DayHeadline, DROPPED_WHY, hasDayDetail } from './DayDetail';

/** Move and skip sit behind the day panel's "more actions" overflow. */
function openMoreActions() {
    const more = screen.queryByRole('button', { name: 'more actions' });
    if (more?.getAttribute('aria-expanded') === 'false') {
        fireEvent.click(more);
    }
}

const TODAY = '2026-06-17';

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
        flagged: false,
        actions: { move: false, skip: false, restore: false },
        move_targets: [],
        move_warnings: {},
        made_up_on: null,
        pending_drop: null,
        override: null,
        ...overrides,
    };
}

/** Thursday's tempo, with Fri/Sat rest days it could move onto. */
const WEEK: EditablePlanDay[] = [
    day({
        id: 1,
        date: '2026-06-18',
        actions: { move: true, skip: true, restore: false },
        move_targets: ['2026-06-19', '2026-06-20'],
    }),
    day({
        id: 2,
        date: '2026-06-19',
        session_type: 'rest',
        segments: [],
        distance_km: 0,
    }),
    day({
        id: 3,
        date: '2026-06-20',
        session_type: 'rest',
        segments: [],
        distance_km: 0,
    }),
];

/** The headline over its detail, as the day panel draws them. */
function renderRow(overrides: Partial<Parameters<typeof DayDetail>[0]> = {}) {
    const props = {
        day: defined(WEEK[0]),
        weekDays: WEEK,
        onMove: vi.fn(),
        onSkip: vi.fn(),
        onUnskip: vi.fn(),
        ...overrides,
    };
    render(
        <>
            <div data-testid="headline">
                <DayHeadline day={props.day} />
            </div>
            {hasDayDetail(props.day) && <DayDetail {...props} />}
        </>,
    );
    return props;
}

const HARD_DAY_WHY =
    'this week already has two hard days, so this one is easy.';

const FAST_FINISH_DROPPED = {
    label: 'finish',
    from: '15 min',
    to: 'easy',
    why: "60 of this week's 60 hard min are spent or booked. the 15-min fast finish doesn't fit.",
};

const headline = () => screen.getByTestId('headline');

describe('DayHeadline and DayDetail', () => {
    it('offers the budget-dropped fast finish back, stating its cost', () => {
        renderRow({
            day: day({
                session_type: 'long',
                budget_change: FAST_FINISH_DROPPED,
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

    it('says why the hard-day count dropped a fast finish and offers it back as a third hard day', () => {
        renderRow({
            day: day({
                session_type: 'long',
                segments: [
                    {
                        key: 'main',
                        minutes: 70,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 12.6,
                        pace_sec_per_km: 400,
                    },
                ],
                prescription_why: HARD_DAY_WHY,
                hard_day_why: HARD_DAY_WHY,
                override: {
                    kind: 'hard_day_drop',
                    state: 'offered',
                    label: 'bring it back · a third hard day this week',
                    reason: 'this week already has two hard days, so the plan made this one easy.',
                },
            }),
        });

        expect(screen.getByText(HARD_DAY_WHY)).toBeInTheDocument();
        expect(screen.queryByText('The point')).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', {
                name: 'bring it back · a third hard day this week',
            }),
        ).toBeInTheDocument();
    });

    it('strikes a fast finish the weekly budget dropped and gives the numbers', () => {
        renderRow({
            day: day({
                session_type: 'long',
                budget_change: FAST_FINISH_DROPPED,
            }),
        });

        expect(within(headline()).getByText('budget full')).toBeInTheDocument();
        expect(screen.getByText('15 min')).toHaveClass('line-through');
        expect(
            screen.getByText(
                "60 of this week's 60 hard min are spent or booked. the 15-min fast finish doesn't fit.",
            ),
        ).toBeInTheDocument();
    });

    it('brings a skipped session back through the caller', () => {
        const { onUnskip } = renderRow({
            day: day({
                skipped: true,
                actions: { move: false, skip: false, restore: true },
            }),
        });

        fireEvent.click(screen.getByRole('button', { name: 'restore' }));

        expect(onUnskip).toHaveBeenCalledOnce();
        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('does not offer restoration when the edit rules withhold it', () => {
        renderRow({ day: day({ skipped: true }) });

        expect(
            screen.queryByRole('button', { name: 'restore' }),
        ).not.toBeInTheDocument();
    });

    it('keeps restoration accessible without segments or move targets', () => {
        const session = day({
            session_type: 'easy',
            skipped: true,
            segments: [],
            actions: { move: false, skip: false, restore: true },
        });
        renderRow({ day: session, weekDays: [session] });

        expect(
            screen.getByRole('button', { name: 'restore' }),
        ).toBeInTheDocument();
    });

    it('summarises the day in its headline', () => {
        renderRow();

        expect(screen.getByText('tempo')).toBeInTheDocument();
        expect(
            screen.getByText('8 km · 30 min (~6 km) at 5:00/km'),
        ).toBeInTheDocument();
    });

    it('heads a capped long run with its heart rate and says the pace may slow late', () => {
        const long = day({
            session_type: 'long',
            hr_cap_bpm: 152,
            segments: [
                {
                    key: 'main',
                    minutes: 110,
                    zone: 'Z2',
                    pace_label: 'easy',
                    km: 18,
                    pace_sec_per_km: 366,
                },
            ],
            distance_km: 18,
            asked_km: 18,
        });
        renderRow({ day: long, weekDays: [long] });

        expect(screen.getByText('18 km · under 152 bpm')).toBeInTheDocument();
        expect(
            screen.getByText(
                "about 6:06/km early on. the pace may slow late as you tire, and that's fine.",
            ),
        ).toBeInTheDocument();
    });

    it('names a time trial in its headline and bar graph, with the aim and what it checks', () => {
        renderRow({
            day: day({
                purpose:
                    'aim around 52:05. checks your fitness so your paces stay honest.',
                session_type: 'tempo',
                distance_km: 10,
                time_trial: { distance_m: 10_000, aim_time_sec: 3_125 },
                segments: [
                    {
                        key: 'main',
                        minutes: 52,
                        zone: 'Z4',
                        pace_label: 'threshold',
                        km: 10,
                        pace_sec_per_km: 313,
                    },
                ],
            }),
        });

        expect(screen.getByText('time trial')).toBeInTheDocument();
        expect(screen.queryByText('tempo')).not.toBeInTheDocument();
        expect(screen.getByText('5:13/km · time trial')).toBeInTheDocument();
        expect(
            screen.getByText(
                'aim around 52:05. checks your fitness so your paces stay honest.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'warm up first like you would before a race, then record the trial as its own run if you can.',
            ),
        ).toBeInTheDocument();
    });

    it("shows race day's splits to read, with no slider", () => {
        renderRow({
            day: day({
                session_type: 'race',
                distance_km: 10,
                pacing: { position: -1, splits: TEN_K_PACING['-1'] ?? [] },
            }),
        });

        expect(screen.getByText('Pacing')).toBeInTheDocument();
        expect(screen.getByText('−0.5%')).toBeInTheDocument();
        expect(screen.getByText('30:35 / 30:25')).toBeInTheDocument();
        expect(
            within(
                screen.getByRole('list', { name: 'target pace per km' }),
            ).getAllByRole('listitem'),
        ).toHaveLength(10);
        expect(screen.queryByRole('slider')).not.toBeInTheDocument();
    });

    it('sets a time trial still to run with the slider, saving to the trial', () => {
        vi.mocked(router.patch).mockReset();
        renderRow({
            day: day({
                id: 9,
                time_trial: { distance_m: 10_000, aim_time_sec: 3_660 },
                pacing: {
                    position: -1,
                    splits: TEN_K_PACING['-1'] ?? [],
                    editable: true,
                    by_position: TEN_K_PACING,
                },
            }),
        });

        const slider = screen.getByRole('slider', { name: 'pacing' });
        fireEvent.change(slider, { target: { value: '2' } });
        fireEvent.click(screen.getByRole('button', { name: 'save' }));

        expect(router.patch).toHaveBeenCalledWith(
            '/plan/sessions/9/pacing',
            { position: 2 },
            expect.objectContaining({ only: ['weeks', 'flash'] }),
        );
    });

    it('shows a trial that has passed or been run as splits to read', () => {
        renderRow({
            day: day({
                time_trial: { distance_m: 10_000, aim_time_sec: 3_660 },
                pacing: {
                    position: 3,
                    splits: TEN_K_PACING['3'] ?? [],
                    editable: false,
                    by_position: TEN_K_PACING,
                },
            }),
        });

        expect(screen.getByText('+1.5%')).toBeInTheDocument();
        expect(screen.queryByRole('slider')).not.toBeInTheDocument();
    });

    it('has detail to show for a pacing day and nothing else', () => {
        const bare = day({ session_type: 'race', segments: [] });

        expect(hasDayDetail(bare)).toBe(false);
        expect(
            hasDayDetail({
                ...bare,
                pacing: { position: -1, splits: TEN_K_PACING['-1'] ?? [] },
            }),
        ).toBe(true);
    });

    it('names goal-pace work in its headline, at the goal pace, with the race it rehearses', () => {
        renderRow({
            day: day({
                purpose: 'rehearsing your 10K goal pace.',
                session_type: 'interval',
                goal_pace: '10k',
                segments: [
                    {
                        key: 'interval',
                        minutes: 4,
                        zone: 'Z4',
                        pace_label: 'threshold',
                        km: 0.8,
                        pace_sec_per_km: 300,
                    },
                ],
            }),
        });

        expect(screen.getByText('goal pace')).toBeInTheDocument();
        expect(screen.queryByText('interval')).not.toBeInTheDocument();
        expect(screen.getByText('5:00/km · goal pace')).toBeInTheDocument();
        expect(
            screen.getByText('8 km · 4 min (~800 m) at 5:00/km'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('rehearsing your 10K goal pace.'),
        ).toBeInTheDocument();
    });

    it('names stepping-stone work in its headline, at the stepping-stone pace, never as goal pace', () => {
        renderRow({
            day: day({
                purpose: 'rehearsing your 10K stepping-stone pace.',
                session_type: 'interval',
                goal_pace: '10k',
                stepping_stone: true,
                segments: [
                    {
                        key: 'interval',
                        minutes: 4,
                        zone: 'Z4',
                        pace_label: 'threshold',
                        km: 0.8,
                        pace_sec_per_km: 291,
                    },
                ],
            }),
        });

        expect(screen.getByText('stepping-stone pace')).toBeInTheDocument();
        expect(
            screen.getByText('4:51/km · stepping-stone pace'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('rehearsing your 10K stepping-stone pace.'),
        ).toBeInTheDocument();
        expect(screen.queryByText(/goal pace/)).not.toBeInTheDocument();
    });

    it('names a fast-finish long run in its headline, its fast block at the pace it runs at', () => {
        renderRow({
            day: day({
                purpose:
                    'the last fifth at your supported 10K pace. rehearses race pace on tired legs.',
                session_type: 'long',
                fast_finish: { pace_kind: '10k', pace_source: 'supported' },
                hr_cap_bpm: 150,
                segments: [
                    {
                        key: 'easy',
                        minutes: 80,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 12,
                        pace_sec_per_km: 400,
                    },
                    {
                        key: 'main',
                        minutes: 20,
                        zone: 'Z4',
                        pace_label: 'threshold',
                        km: 4,
                        pace_sec_per_km: 290,
                    },
                ],
            }),
        });

        expect(
            screen.getByText('long run with a fast finish'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('4:50/km · supported 10K pace'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'the last fifth at your supported 10K pace. rehearses race pace on tired legs.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/goal pace/)).not.toBeInTheDocument();
    });

    it('names an unsupported marathon race long by its stepping-stone pace', () => {
        renderRow({
            day: day({
                purpose:
                    'long run with a block at your marathon stepping-stone pace. rehearses race day on tired legs.',
                session_type: 'long',
                race_long: {
                    pace_kind: 'marathon',
                    pace_source: 'stepping_stone',
                },
                segments: [
                    {
                        key: 'easy',
                        minutes: 90,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 14,
                        pace_sec_per_km: 400,
                    },
                    {
                        key: 'main',
                        minutes: 40,
                        zone: 'Z3',
                        pace_label: 'marathon',
                        km: 8,
                        pace_sec_per_km: 330,
                    },
                ],
            }),
        });

        expect(
            screen.getByText('long run with stepping-stone work'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('5:30/km · stepping-stone pace'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'long run with a block at your marathon stepping-stone pace. rehearses race day on tired legs.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/goal pace/)).not.toBeInTheDocument();
    });

    it('says ambitious stepping-stone work closes at goal pace', () => {
        renderRow({
            day: day({
                purpose:
                    'rehearsing your 10K stepping-stone pace, closing at goal pace.',
                session_type: 'interval',
                goal_pace: '10k',
                stepping_stone: true,
                closes_at_goal_pace: true,
            }),
        });

        expect(
            screen.getByText(
                'rehearsing your 10K stepping-stone pace, closing at goal pace.',
            ),
        ).toBeInTheDocument();
    });

    /**
     * The week-adjustment arrow points the way the ask actually moved.
     */
    it("tags a trimmed day 'trimmed' but keeps the old value out of the headline, then explains it in the detail", () => {
        renderRow({ day: day({ distance_km: 3, asked_km: 8 }) });

        expect(screen.getByText('trimmed')).toBeInTheDocument();
        expect(headline()).not.toHaveTextContent(/\b8\b/);

        expect(screen.getByText('km')).toBeInTheDocument();
        expect(screen.getByText('8')).toBeInTheDocument();
        expect(screen.getByText('3')).toBeInTheDocument();
        expect(screen.getByText('ahead on the week')).toBeInTheDocument();
        expect(screen.getByText('↓')).toHaveClass('text-text-2');
    });

    it("shows the week-fit delta pointing up when the week's redistribution raised the ask", () => {
        renderRow({ day: day({ distance_km: 4.1, asked_km: 3.6 }) });

        expect(screen.getByText('3.6')).toBeInTheDocument();
        expect(screen.getByText('4.1')).toBeInTheDocument();
        expect(screen.getByText('↑')).toBeInTheDocument();
        expect(screen.getAllByText('topped up')).toHaveLength(1);
        expect(screen.getByText('making up the week')).toBeInTheDocument();
    });

    it('stays quiet about a resize too small to matter', () => {
        renderRow({ day: day({ distance_km: 10.3, asked_km: 10.4 }) });

        expect(screen.queryByText('trimmed')).not.toBeInTheDocument();
    });

    it('stays quiet when the redistributed figure matches what was asked', () => {
        renderRow({ day: day({ distance_km: 8, asked_km: 8 }) });

        expect(screen.queryByText('trimmed')).not.toBeInTheDocument();
    });

    it('stays quiet once the day is graded, even if distance and ask differ', () => {
        renderRow({
            day: day({
                distance_km: 3,
                asked_km: 8,
                status: 'done',
                prescribed_km: 8,
                actual_km: 8,
            }),
        });

        expect(screen.queryByText('trimmed')).not.toBeInTheDocument();
    });

    it('labels a scored day with its verdict and score', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'partial',
                compliance_score: 60,
            }),
        });

        expect(screen.getByText('partial · 60%')).toBeInTheDocument();
    });

    it("carries the verdict's glyph beside its label, never as the only signal", () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'partial',
                compliance_score: 60,
            }),
        });

        expect(
            screen
                .getByText('partial · 60%')
                .querySelector('[data-icon="CircleDashed"]'),
        ).not.toBe(null);
    });

    it('keeps the status word neutral: effort colours mark effort, not verdicts', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'overreached',
                compliance_score: 161,
            }),
        });

        expect(screen.getByText('overreached · 161%')).toHaveClass(
            'text-text-2',
        );
    });

    it('labels an overrun as distance completion without hiding the verdict', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'overreached',
                compliance_score: 161,
                prescribed_km: 6.2,
                actual_km: 10,
                credited_km: 10,
            }),
        });

        expect(
            screen.getByText('overreached · 10.0 of 6.2 km · 161% distance'),
        ).toBeInTheDocument();
    });

    it('labels the credited run distance separately from the day total', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'overreached',
                compliance_score: 113,
                prescribed_km: 8,
                actual_km: 10,
                credited_km: 9,
            }),
        });

        expect(
            screen.getByText(
                'overreached · 10.0 km logged · 9.0 of 8.0 km counted · 113% distance',
            ),
        ).toBeInTheDocument();
    });

    it('says what a verdict means, distance and intent together', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'partial',
                compliance_score: 84,
            }),
        });

        expect(screen.getByText('partial · 84%')).toHaveAttribute(
            'title',
            'short on the distance, or the run missed what the session was for',
        );
    });

    it('reads an excused upcoming day as skipped before the scorer has run', () => {
        renderRow({ day: day({ skipped: true }) });

        expect(screen.getByText('skipped')).toBeInTheDocument();
    });

    it('shows nothing but the plan on a day still ahead', () => {
        renderRow();

        expect(screen.queryByText('Done')).not.toBeInTheDocument();
    });

    it("says what a quality session is for, and why today's dose moved", () => {
        renderRow({
            day: day({
                purpose:
                    'comfortably hard. teaches you to hold a pace without tipping over.',
                prescription_why: 'a step up. you hit the last one.',
            }),
        });

        expect(screen.getByText('The point')).toBeInTheDocument();
        expect(
            screen.getByText(
                'comfortably hard. teaches you to hold a pace without tipping over.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText('a step up. you hit the last one.'),
        ).toBeInTheDocument();
    });

    it('ends the point with why the fall-off tilted the session', () => {
        renderRow({
            day: day({
                prescription_why: 'a step up. you hit the last one.',
                fall_off_tilt: 'endurance',
            }),
        });

        const line = screen.getByText(
            'threshold this week: your pace fades over longer distances.',
        );
        expect(line).toHaveClass('mt-1', 'text-xs', 'italic', 'text-text-2');
        expect(line.previousElementSibling).toHaveTextContent(
            'a step up. you hit the last one.',
        );
        expect(line.nextElementSibling).toBeNull();
    });

    it('shows no tilt line on an untilted session', () => {
        renderRow({ day: day() });

        expect(screen.queryByText(/this week:/)).not.toBeInTheDocument();
    });

    it('says why a quality day was kept easy', () => {
        renderRow({
            day: day({
                session_type: 'easy',
                segments: [
                    {
                        key: 'main',
                        minutes: 40,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 6,
                        pace_sec_per_km: 400,
                    },
                ],
                prescription_why: 'kept easy. too close to another hard day.',
            }),
        });

        expect(
            screen.getByText('kept easy. too close to another hard day.'),
        ).toBeInTheDocument();
    });

    it('offers move and skip on a day still ahead', () => {
        renderRow();

        openMoreActions();
        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
        openMoreActions();
        expect(
            screen.getByRole('button', { name: /^skip$/i }),
        ).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'more actions' }));
        expect(screen.queryByRole('button', { name: /^skip$/i })).toBeNull();
    });

    it('offers move and skip on today when the edit rules allow them', () => {
        renderRow({
            day: day({
                date: TODAY,
                actions: { move: true, skip: true, restore: false },
                move_targets: ['2026-06-19'],
            }),
        });

        openMoreActions();
        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
        openMoreActions();
        expect(
            screen.getByRole('button', { name: /^skip$/i }),
        ).toBeInTheDocument();
    });

    it('offers move alone on an unrun past day of this week', () => {
        renderRow({
            day: day({
                date: '2026-06-16',
                status: 'missed',
                actions: { move: true, skip: false, restore: false },
                move_targets: ['2026-06-19'],
            }),
        });

        openMoreActions();
        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('offers neither when the edit rules withhold both', () => {
        renderRow({ day: day({ date: '2026-06-15', status: 'done' }) });

        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^move$/i }),
        ).not.toBeInTheDocument();
        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('offers neither move nor skip on a rest day with a logged run', () => {
        renderRow({
            day: day({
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

        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^move$/i }),
        ).not.toBeInTheDocument();
        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('does not offer skip twice on an already-excused day', () => {
        renderRow({
            day: day({
                skipped: true,
                actions: { move: true, skip: false, restore: true },
                move_targets: ['2026-06-19'],
            }),
        });

        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^skip$/i }),
        ).not.toBeInTheDocument();
    });

    it('skips through to the caller', () => {
        const { onSkip } = renderRow();
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^skip$/i }));

        expect(onSkip).toHaveBeenCalledOnce();
    });

    it("offers a weekday picker whose only enabled targets are the day's move targets", () => {
        renderRow();
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));

        expect(screen.getByRole('button', { name: 'Fri' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Sat' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Thu' })).toBeDisabled();
    });

    it('moves onto the picked day and closes the picker', () => {
        const { onMove } = renderRow();
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));
        fireEvent.click(screen.getByRole('button', { name: 'Fri' }));

        expect(onMove).toHaveBeenCalledWith('2026-06-19');
        openMoreActions();
        expect(
            screen.getByRole('button', { name: /^move$/i }),
        ).toBeInTheDocument();
    });

    it('offers a training day as a swap and warns which hard day a target sits beside', () => {
        const long = day({
            id: 5,
            date: '2026-06-21',
            session_type: 'long',
        });
        const tempo = day({
            ...defined(WEEK[0]),
            move_targets: ['2026-06-19', '2026-06-21'],
            move_warnings: {
                '2026-06-19': { beside: '2026-06-18', session_type: 'tempo' },
            },
        });
        renderRow({ day: tempo, weekDays: [...WEEK, long] });
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));

        const friday = screen.getByRole('button', { name: 'Fri' });
        expect(friday).toHaveAttribute(
            'title',
            "move to fri, beside thu's tempo",
        );
        expect(friday).toHaveClass('border-citrus');
        expect(screen.getByRole('button', { name: 'Sun' })).toHaveAttribute(
            'title',
            "swap with sun's long run",
        );
        expect(screen.getByRole('button', { name: 'Sun' })).not.toHaveClass(
            'border-citrus',
        );
        expect(screen.getByText("fri · beside thu's tempo")).toHaveClass(
            'text-citrus-ink',
        );
    });

    it('enables a past rest day the edit rules offer as a target', () => {
        const pastRest = day({
            id: 4,
            date: '2026-06-15',
            session_type: 'rest',
            segments: [],
            distance_km: 0,
        });
        const missed = day({
            date: '2026-06-16',
            status: 'missed',
            actions: { move: true, skip: false, restore: false },
            move_targets: ['2026-06-15'],
        });
        renderRow({ day: missed, weekDays: [pastRest, missed] });
        openMoreActions();
        fireEvent.click(screen.getByRole('button', { name: /^move$/i }));

        expect(screen.getByRole('button', { name: 'Mon' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Tue' })).toBeDisabled();
    });

    it('hides move when the edit rules offer no target', () => {
        const noTargets = [day({ id: 1, date: '2026-06-18' })];
        renderRow({ day: noTargets[0], weekDays: noTargets });

        openMoreActions();
        expect(
            screen.queryByRole('button', { name: /^move$/i }),
        ).not.toBeInTheDocument();
    });

    it('says when a day emptied by a make-up was made up', () => {
        const emptied = day({
            date: '2026-06-16',
            session_type: 'rest',
            segments: [],
            distance_km: 0,
            status: 'done',
            made_up_on: '2026-06-17',
        });
        renderRow({ day: emptied, weekDays: [emptied] });

        expect(screen.getByText('made up on Wed')).toBeInTheDocument();
    });

    it('links to what was actually run', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'done',
                actual_km: 8.1,
                activities: [
                    { id: 42, km: 8.1, seconds: 2720, started_at: '06:00' },
                ],
            }),
        });

        const link = screen.getByRole('link', { name: /view activity/i });
        expect(link).toHaveAttribute('href', '/activities/42');
        expect(link).toHaveAccessibleName(
            'view activity · 06:00 · 8.1 km · 45:20',
        );
    });

    /**
     * Reported from prod: a 5 km and a 7 km session on one day rendered as a
     * single "12 km · 55:00" — the day's summed distance beside the longer
     * run's clock, an impossible 4:35/km that the athlete never ran.
     */
    it('gives a two-session day one line per run, each with its own time', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'done',
                actual_km: 12,
                activities: [
                    { id: 11, km: 5, seconds: 1380, started_at: '06:00' },
                    { id: 12, km: 7, seconds: 3300, started_at: '06:00' },
                ],
            }),
        });

        const links = screen.getAllByRole('link', { name: /view activity/i });
        expect(links).toHaveLength(2);
        expect(links[0]).toHaveAttribute('href', '/activities/11');
        expect(links[0]).toHaveAccessibleName(
            'view activity · 06:00 · 5 km · 23:00',
        );
        expect(links[1]).toHaveAttribute('href', '/activities/12');
        expect(links[1]).toHaveAccessibleName(
            'view activity · 06:00 · 7 km · 55:00',
        );
        // The summed distance must never appear beside one run's duration.
        expect(screen.queryByText(/12 km · 55:00/)).not.toBeInTheDocument();
    });

    it('lists every run, each led by its start time', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                actual_km: 15,
                activities: [
                    { id: 21, km: 5, seconds: 1500, started_at: '05:40' },
                    { id: 22, km: 5, seconds: 1500, started_at: '12:10' },
                    { id: 23, km: 5, seconds: 1500, started_at: '18:30' },
                ],
            }),
        });

        const links = screen.getAllByRole('link', { name: /view activity/i });
        expect(links).toHaveLength(3);
        expect(links[0]).toHaveTextContent(/^05:40/);
        expect(links[2]).toHaveTextContent(/^18:30/);
    });

    it('shows no activity link on a day with nothing logged', () => {
        renderRow({ day: day({ date: '2026-06-15', activities: [] }) });

        expect(
            screen.queryByRole('link', { name: /view activity/i }),
        ).not.toBeInTheDocument();
    });

    it('sums every run when a rest day was run more than once', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                session_type: 'rest',
                segments: [],
                distance_km: 0,
                status: 'done',
                ran_anyway: true,
                prescribed_km: null,
                actual_km: 12,
                activities: [
                    { id: 11, km: 5, seconds: 1380, started_at: '06:00' },
                    { id: 12, km: 7, seconds: 3300, started_at: '06:00' },
                ],
            }),
        });

        expect(
            screen.getByText('ran anyway · 12 km · 1:18:00'),
        ).toBeInTheDocument();
    });

    it('calls out a rest day that was run anyway', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                session_type: 'rest',
                segments: [],
                distance_km: 0,
                status: 'done',
                ran_anyway: true,
                prescribed_km: null,
                actual_km: 5,
                activities: [
                    { id: 7, km: 5, seconds: 1800, started_at: '06:00' },
                ],
            }),
        });

        expect(
            screen.getByText('ran anyway · 5 km · 30:00'),
        ).toBeInTheDocument();
    });

    it('keeps a pinned day leading with the safety advice as one line, not a second session', () => {
        renderRow({
            day: day({
                date: TODAY,
                distance_km: 9.1,
                pinned: true,
                advice_note: 'Eased off, you slept badly.',
            }),
        });

        expect(
            screen.getByText('9.1 km · 30 min (~6 km) at 5:00/km'),
        ).toBeInTheDocument();
        expect(screen.queryByText('eased today')).not.toBeInTheDocument();
        expect(
            screen.getByText('Eased off, you slept badly.'),
        ).toBeInTheDocument();
    });

    /**
     * The real case: a tempo eased to easy with its distance held. The row
     * headlines the easy run, tempo is only context, and an unrun eased day
     * has a reason for the ease but no read yet — there is no run to read.
     */
    it('headlines an eased day as the eased session, with only the reason showing before it is run', () => {
        renderRow({
            day: day({
                date: TODAY,
                session_type: 'easy',
                distance_km: 6.4,
                asked_km: 6.4,
                segments: [
                    {
                        key: 'main',
                        minutes: 43,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 6.4,
                        pace_sec_per_km: 403,
                    },
                ],
                eased_from: {
                    session_type: 'tempo',
                    distance_km: null,
                    voice: 'legs are still carrying the weekend, so today runs easy.',
                },
            }),
        });

        expect(screen.getByText('6.4 km · 6:43/km')).toBeInTheDocument();
        // The headline carries the "eased" tag, and the detail's change row
        // carries its own copy alongside it.
        expect(screen.getAllByText('eased')).toHaveLength(2);
        // The type change is a labelled row in the detail: the
        // replaced type struck through, the eased-into type at normal
        // weight — no distance row since it held.
        expect(screen.getByText('type')).toBeInTheDocument();
        expect(screen.queryByText('km')).not.toBeInTheDocument();
        expect(document.body).toHaveTextContent(/tempo\s*→\s*easy/);
        expect(
            screen.getByText(
                'legs are still carrying the weekend, so today runs easy.',
            ),
        ).toBeInTheDocument();
    });

    /**
     * A pace-only ease keeps type and distance — no "eased from" line, since
     * neither moved — and shows the step-down as an arrow, since the day's
     * own segments already carry the slower (eased) pace.
     */
    it('shows a pace-only ease as a pace arrow, with type and distance unchanged', () => {
        renderRow({
            day: day({
                date: TODAY,
                session_type: 'long',
                distance_km: 20,
                asked_km: 20,
                segments: [
                    {
                        key: 'main',
                        minutes: 133,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 20,
                        pace_sec_per_km: 400,
                    },
                ],
                pace_eased_from: {
                    pace_sec_per_km: 360,
                    voice: "your form's a little flat, so run this one at the easy end of your range.",
                },
            }),
        });

        expect(screen.getByText('20 km · 6:40/km')).toBeInTheDocument();
        expect(screen.getByText('pace')).toBeInTheDocument();
        expect(document.body).toHaveTextContent('6:00');
        expect(document.body).toHaveTextContent('6:40/km');
        // Pace never gets a directional arrow or colour — a bigger number is
        // an easier day, not a "down" one.
        expect(screen.getByText('→')).toHaveClass('text-text-2');
        expect(screen.queryByText('↑')).not.toBeInTheDocument();
        expect(screen.queryByText('↓')).not.toBeInTheDocument();
        // One "eased" tag on the headline, one on the detail's change row.
        expect(screen.getAllByText('eased')).toHaveLength(2);
        expect(
            screen.queryByText('eased from long run'),
        ).not.toBeInTheDocument();
        expect(
            screen.getByText(
                "your form's a little flat, so run this one at the easy end of your range.",
            ),
        ).toBeInTheDocument();
    });

    it('drops the pace-ease voice, but keeps the pace delta, once the day is credited', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'done',
                session_type: 'long',
                segments: [
                    {
                        key: 'main',
                        minutes: 133,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 20,
                        pace_sec_per_km: 400,
                    },
                ],
                pace_eased_from: { pace_sec_per_km: 360, voice: null },
            }),
        });

        expect(document.body).toHaveTextContent('6:00');
        expect(document.body).toHaveTextContent('6:40/km');
    });

    /**
     * Even combined on one (synthetic) day, each change stays a short delta
     * pair rather than turning into a paragraph.
     */
    it('renders all three change kinds together, each as its own short delta line', () => {
        renderRow({
            day: day({
                date: TODAY,
                session_type: 'easy',
                distance_km: 4.1,
                asked_km: 3.6,
                segments: [
                    {
                        key: 'main',
                        minutes: 27,
                        zone: 'Z2',
                        pace_label: 'easy',
                        km: 4.1,
                        pace_sec_per_km: 400,
                    },
                ],
                eased_from: {
                    session_type: 'tempo',
                    distance_km: 5.9,
                    voice: null,
                },
                pace_eased_from: { pace_sec_per_km: 360, voice: null },
            }),
        });

        // Headline: current numbers plus at most two small tags — never
        // more, and never the old values or the arrows.
        const trigger = headline();
        expect(trigger).toHaveTextContent('4.1 km · 6:40/km');
        expect(within(trigger).getByText('eased')).toBeInTheDocument();
        expect(within(trigger).getByText('topped up')).toBeInTheDocument();
        expect(trigger).not.toHaveTextContent('5.9');
        expect(trigger).not.toHaveTextContent('3.6');
        expect(trigger).not.toHaveTextContent('tempo');

        // Detail: one labelled row per changed thing, each its own short
        // line rather than a paragraph.
        expect(document.body).toHaveTextContent(/tempo\s*→\s*easy/);
        expect(document.body).toHaveTextContent(/5\.9\s*[↑↓]\s*4\.1/);
        expect(document.body).toHaveTextContent(/6:00\s*→\s*6:40\/km/);
        expect(document.body).toHaveTextContent(/3\.6\s*[↑↓]\s*4\.1/);
        expect(screen.getByText('type')).toBeInTheDocument();
        expect(screen.getAllByText('km')).toHaveLength(2); // the eased-distance row and the week-fit row
        expect(screen.getByText('pace')).toBeInTheDocument();
        // "eased" tags the headline plus the type/km/pace rows (4); the week
        // resize tags the headline and explains itself on its own row.
        expect(screen.getAllByText('eased')).toHaveLength(4);
        expect(screen.getByText('making up the week')).toBeInTheDocument();
    });

    it('keeps the headline informative via its tags, and leaves the full change to the detail', () => {
        renderRow({
            day: day({
                date: TODAY,
                session_type: 'easy',
                distance_km: 4.1,
                eased_from: {
                    session_type: 'tempo',
                    distance_km: 5.9,
                    voice: null,
                },
            }),
        });

        const trigger = headline();
        expect(trigger).toHaveTextContent(/eased/);
        expect(trigger).not.toHaveTextContent(/tempo/);

        expect(document.body).toHaveTextContent(/tempo\s*→\s*easy/);
        expect(document.body).toHaveTextContent(/5\.9\s*[↑↓]\s*4\.1/);
    });

    /** A finished day states what it came to; the second-menu prompt is gone,
     *  and the server ships no advice once the day is credited. */
    it('explains a long day whose distance arrived in pieces', () => {
        renderRow({
            day: day({
                date: TODAY,
                status: 'partial',
                advice_note: null,
                credit_note:
                    'the distance was there, but not in one run. a long day is time on feet in one go.',
            }),
        });

        expect(screen.getByText(/not in one run/)).toBeInTheDocument();
    });

    it('shows no advice line on a day nothing eased', () => {
        renderRow();

        expect(screen.queryByText('eased today')).not.toBeInTheDocument();
    });

    it('states both recorded facts on a day the plan has judged, one side per line: what it asked for, and what was run', () => {
        renderRow({
            day: day({ prescribed_km: 6, actual_km: 5, distance_km: 8 }),
        });

        expect(
            screen.getByText('asked 6 km · 30 min (~6 km) at 5:00/km'),
        ).toBeInTheDocument();
        expect(screen.getByText('ran 5 km')).toBeInTheDocument();
        expect(screen.queryByText(/8 km/)).not.toBeInTheDocument();
    });

    it('keeps the two numbers straight on a day that went long', () => {
        renderRow({
            day: day({ prescribed_km: 9, actual_km: 12, distance_km: 8 }),
        });

        expect(
            screen.getByText('asked 9 km · 30 min (~6 km) at 5:00/km'),
        ).toBeInTheDocument();
        expect(screen.getByText('ran 12 km')).toBeInTheDocument();
    });

    it('shows the ask alone on a day that has not been judged yet', () => {
        renderRow({ day: day({ prescribed_km: null, distance_km: 8 }) });

        expect(screen.getByText(/8 km/)).toBeInTheDocument();
    });

    /**
     * Once the day is credited, both paces show, each labelled with its own
     * word.
     */
    it('labels both paces once the day has a credited run', () => {
        renderRow({
            day: day({
                status: 'done',
                prescribed_km: 6.4,
                actual_km: 5.3,
                ran_pace_sec_per_km: 403,
                segments: [
                    {
                        key: 'main',
                        minutes: 30,
                        zone: 'Z4',
                        pace_label: 'threshold',
                        km: 5.2,
                        pace_sec_per_km: 332,
                    },
                ],
            }),
        });

        expect(
            screen.getByText('asked 6.4 km · 30 min (~5.4 km) at 5:32/km'),
        ).toBeInTheDocument();
        expect(screen.getByText('ran 5.3 km · 6:43/km')).toBeInTheDocument();
    });

    it('shows the pace as before on a day still unrun', () => {
        renderRow({
            day: day({
                status: 'planned',
                prescribed_km: null,
                ran_pace_sec_per_km: null,
            }),
        });

        expect(
            screen.getByText('8 km · 30 min (~6 km) at 5:00/km'),
        ).toBeInTheDocument();
        expect(screen.queryByText(/target/)).not.toBeInTheDocument();
        expect(screen.queryByText(/ran \d+:\d+\/km/)).not.toBeInTheDocument();
    });

    it('never mixes both sides on one line once the day is graded', () => {
        renderRow({
            day: day({
                status: 'done',
                prescribed_km: 6.4,
                actual_km: 5.3,
                ran_pace_sec_per_km: 403,
                segments: [
                    {
                        key: 'main',
                        minutes: 30,
                        zone: 'Z4',
                        pace_label: 'threshold',
                        km: 5.2,
                        pace_sec_per_km: 332,
                    },
                ],
            }),
        });

        // The old sentence mixed distance from both sides on one line and the
        // pace on another, unlabelled. Each side now owns one line with its
        // own distance and pace together.
        expect(screen.queryByText(/km asked · .* km run/)).toBeNull();
        expect(screen.queryByText(/target .* · ran /)).toBeNull();
        expect(screen.getByText('ran 5.3 km · 6:43/km')).toBeInTheDocument();
    });

    it('reads an easy day run too hard as ran hot, with the evidence in the detail', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                session_type: 'easy',
                status: 'overreached',
                compliance_score: 103,
                prescribed_km: 6.8,
                actual_km: 7,
                credited_km: 7,
                ran_hot: true,
                result_note:
                    'it ran harder than the easy effort the day asked for.',
            }),
        });

        expect(screen.getByText(/^ran hot/)).toBeInTheDocument();
        expect(screen.queryByText(/^overreached/)).not.toBeInTheDocument();

        expect(
            screen.getByText(
                'it ran harder than the easy effort the day asked for.',
            ),
        ).toBeInTheDocument();
    });

    it('keeps overreached for a day that simply ran well past its distance', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                session_type: 'easy',
                status: 'overreached',
                compliance_score: 140,
                prescribed_km: 5,
                actual_km: 7,
                credited_km: 7,
            }),
        });

        expect(screen.getByText(/^overreached/)).toBeInTheDocument();
    });
});

const REST = day({
    id: 2,
    date: '2026-06-19',
    session_type: 'rest',
    segments: [],
    distance_km: 0,
});

describe('hasDayDetail', () => {
    it('has detail for a sized session still ahead', () => {
        expect(hasDayDetail(day())).toBe(true);
    });

    it('has none for a plain rest day', () => {
        expect(hasDayDetail(REST)).toBe(false);
    });

    it('has detail for an unsized day whose only extra is its dropped session', () => {
        expect(
            hasDayDetail(
                day({
                    segments: [],
                    dropped_from: { session_type: 'tempo', time_trial: false },
                }),
            ),
        ).toBe(true);
    });

    it('has detail for a day carrying safety advice even with no segments', () => {
        expect(
            hasDayDetail(
                day({
                    date: TODAY,
                    segments: [],
                    advice_note: 'legs need it.',
                }),
            ),
        ).toBe(true);
    });
});

describe('DayDetail override', () => {
    it('shows the day the athlete chose to run as written, with its undo', () => {
        renderRow({
            day: day({
                override: {
                    kind: 'readiness_ease',
                    state: 'taken',
                    note: 'you chose to run this one as written.',
                    undoable: true,
                },
            }),
        });

        expect(
            screen.getByText('you chose to run this one as written.'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'ease it again' }),
        ).toBeInTheDocument();
    });
    it('shows a dropped day from monday as the same easy line, with its bring-back and the full reason behind why', () => {
        renderRow({
            day: day({
                session_type: 'easy',
                dropped_from: { session_type: 'tempo', time_trial: false },
                override: {
                    kind: 'weekly_drop',
                    state: 'offered',
                    label: "bring back thursday's tempo",
                    reason: 'one less quality session.',
                },
            }),
        });

        const why = screen.getByRole('button', { name: 'why' });
        expect(why.closest('p')).toHaveTextContent(
            /^in place of your tempo\. why$/,
        );
        expect(screen.queryByText(DROPPED_WHY)).toBeNull();
        expect(screen.queryByText('one less quality session.')).toBeNull();
        expect(document.querySelector('.line-through')).toBeNull();
        expect(
            screen.getByRole('button', {
                name: "bring back thursday's tempo",
            }),
        ).toBeInTheDocument();
        fireEvent.click(why);
        expect(screen.getByText('one less quality session.')).toBeVisible();
    });

    it('opens the plain reason behind why on a dropped day with no bring-back left', () => {
        renderRow({
            day: day({
                session_type: 'easy',
                dropped_from: { session_type: 'tempo', time_trial: false },
            }),
        });

        expect(screen.queryByText(DROPPED_WHY)).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'why' }));
        expect(screen.getByText(DROPPED_WHY)).toBeVisible();
    });

    it('spaces a trimmed row below a dropped day', () => {
        renderRow({
            day: day({
                session_type: 'easy',
                distance_km: 3,
                asked_km: 8,
                dropped_from: { session_type: 'tempo', time_trial: false },
            }),
        });

        expect(screen.getByText('ahead on the week').closest('p')).toHaveClass(
            'mt-2',
        );
    });

    it("spaces a trimmed row below next week's in-place-of line", () => {
        renderRow({
            day: day({
                session_type: 'easy',
                distance_km: 3,
                asked_km: 8,
                pending_drop: {
                    session_type: 'tempo',
                    time_trial: false,
                    why: "friday's long run went 18 min over your heart-rate cap",
                    blocker: null,
                },
            }),
        });

        expect(screen.getByText('ahead on the week').closest('p')).toHaveClass(
            'mt-2',
        );
    });

    it('names a dropped time trial as a time trial', () => {
        renderRow({
            day: day({
                session_type: 'easy',
                dropped_from: { session_type: 'interval', time_trial: true },
            }),
        });

        expect(
            screen.getByText(/^in place of your time trial\./),
        ).toBeInTheDocument();
    });

    it('names a dropped baseline trial as a baseline trial', () => {
        renderRow({
            day: day({
                session_type: 'easy',
                dropped_from: {
                    session_type: 'interval',
                    time_trial: true,
                    baseline: true,
                },
            }),
        });

        expect(
            screen.getByText(/^in place of your baseline trial\./),
        ).toBeInTheDocument();
    });

    it("says next week's day runs easy in place of its time trial, with the swap-back behind why", () => {
        renderRow({
            day: day({
                date: '2026-06-24',
                session_type: 'easy',
                segments: [],
                pending_drop: {
                    session_type: 'interval',
                    time_trial: true,
                    why: "friday's long run went 18 min over your heart-rate cap",
                    blocker: null,
                },
            }),
        });

        const why = screen.getByRole('button', { name: 'why' });
        expect(why.closest('p')).toHaveTextContent(
            /^in place of your time trial\. why$/,
        );
        expect(screen.queryByText(/from monday/)).toBeNull();
        expect(document.querySelector('.line-through')).toBeNull();
        expect(screen.queryByText(/heart-rate cap/)).toBeNull();
        fireEvent.click(why);
        expect(why).toHaveAttribute('aria-expanded', 'true');
        expect(
            screen.getByText(
                "friday's long run went 18 min over your heart-rate cap, so wednesday runs easy. once the week starts you can swap the trial back in.",
            ),
        ).toBeVisible();
    });

    it("says next week's dropped session stays easy near the race", () => {
        renderRow({
            day: day({
                date: '2026-06-24',
                session_type: 'easy',
                pending_drop: {
                    session_type: 'tempo',
                    time_trial: false,
                    why: "tuesday's easy (16 min) and thursday's easy (17 min) went over your heart-rate cap",
                    blocker: 'race week',
                },
            }),
        });

        expect(
            screen.getByText(/^in place of your tempo\./),
        ).toBeInTheDocument();
        expect(screen.queryByText(/can't bring back/)).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'why' }));
        expect(
            screen.getByText(
                "tuesday's easy (16 min) and thursday's easy (17 min) went over your heart-rate cap, so wednesday runs easy. it's race week, so it stays that way.",
            ),
        ).toBeVisible();
    });

    it('names the rule that refuses a bring-back, with the full reason behind the why link on its reason line', () => {
        renderRow({
            day: day({
                session_type: 'easy',
                dropped_from: { session_type: 'tempo', time_trial: false },
                override: {
                    kind: 'weekly_drop',
                    state: 'locked',
                    blocker: 'race week',
                    reason: 'one less quality session. the weeks closest to a race stay as the plan set them.',
                },
            }),
        });

        expect(
            screen.getByText("can't bring back: race week"),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /bring back/ })).toBeNull();
        expect(screen.queryByText(/the weeks closest to a race/)).toBeNull();
        const why = screen.getByRole('button', { name: 'why' });
        expect(why.closest('p')).toHaveTextContent(
            /^in place of your tempo\. why$/,
        );
        fireEvent.click(why);
        expect(why).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByText(/the weeks closest to a race/)).toBeVisible();
    });

    it('shows a day the hard-day count made easy as hard → easy, with its one-line why', () => {
        renderRow({
            day: day({
                prescription_why: HARD_DAY_WHY,
                hard_day_why: HARD_DAY_WHY,
                override: {
                    kind: 'hard_day_drop',
                    state: 'locked',
                    blocker: "this week's bring-back went to monday",
                    reason: 'r',
                },
            }),
        });

        expect(screen.getByText('hard')).toHaveClass('line-through');
        expect(screen.getByText(HARD_DAY_WHY)).toBeInTheDocument();
    });

    it('keeps the hard → easy row once the day has passed and no bring-back is left', () => {
        renderRow({
            day: day({
                date: '2026-06-15',
                status: 'done',
                prescription_why: HARD_DAY_WHY,
                hard_day_why: HARD_DAY_WHY,
                override: null,
            }),
        });

        expect(screen.getByText('hard')).toHaveClass('line-through');
        expect(screen.getByText(HARD_DAY_WHY)).toBeInTheDocument();
    });

    it('keeps move and skip behind the more actions overflow', () => {
        renderRow({
            day: day({
                date: TODAY,
                actions: { move: true, skip: true, restore: false },
            }),
        });

        expect(screen.queryByRole('button', { name: /^skip$/i })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'more actions' }));
        expect(
            screen.getByRole('button', { name: /^skip$/i }),
        ).toBeInTheDocument();
    });
});

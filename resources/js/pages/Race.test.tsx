import { router, usePoll } from '@inertiajs/react';
import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type {
    LaterRace,
    LongestRunShortfall,
    PastRace,
    RaceDetails,
} from '@/types/inertia';

import { TEN_K_PACING } from '@/components/catalogue/fixtures';
import { RACE_DEMO_BLOCKED } from '@/lib/raceGoal';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockDeferred, setMockPage } from '@/test/setup';

import Race from './Race';

preloadIslands(nudgeDialog, () => import('@/components/race/RaceGoalForm'));

const RACE: RaceDetails = {
    id: 1,
    race_date: '2026-12-06',
    distance_m: 10_000,
    goal_time_sec: 3_000,
    name: 'Jakarta 10K',
    ambition: {
        state: 'on_track',
        target_time_sec: 3_000,
        target_pace_sec_per_km: 300,
        supported_time_sec: 3_050,
        prescribed_time_sec: 3_000,
        gap_pct: 1.6,
        evidence_confidence: 'confirmed',
        stepping_stone_time_sec: null,
        stepping_stone_pace_sec_per_km: null,
        basis: null,
    },
    support: { mode: 'road', dedicated_preparation: true, limitation: null },
    history: [],
    target_kept: false,
    date_kept: false,
    race_week: false,
    ran: false,
};

const UNSUPPORTED_RACE: RaceDetails = {
    ...RACE,
    ambition: {
        ...RACE.ambition,
        state: 'unsupported',
        supported_time_sec: 3_300,
        prescribed_time_sec: 3_300,
        gap_pct: 9.1,
        stepping_stone_time_sec: 3_201,
        stepping_stone_pace_sec_per_km: 320,
    },
};

const SHORT_LONG_RUN: LongestRunShortfall = { km: 7.7, tapering: false };

const LATER_RACE: LaterRace = { race_date: '2027-01-10', long_run_km: 10 };

const PAST_RACE: PastRace = {
    id: 9,
    race_date: '2026-10-04',
    distance_m: 21_097,
    goal_time_sec: 7_000,
    name: 'Bandung Half',
    outcome: {
        state: 'pending',
        finish_time_sec: null,
        activity_id: null,
        recorded_at: null,
        suggestion: null,
    },
};

const PROJECTION = {
    predicted_sec: 3_100,
    low_sec: 2_900,
    high_sec: 3_300,
    exponent: 1.06,
    sample_size: 2,
    confidence: 'medium' as const,
    window: 'recent' as const,
};

function openRow(name: RegExp) {
    fireEvent.click(screen.getByRole('button', { name }));
}

describe('Race', () => {
    it('names the effort the supported time rests on, with no ask to confirm it', () => {
        render(
            <Race
                has_race
                race={{
                    ...RACE,
                    ambition: {
                        ...RACE.ambition,
                        evidence_confidence: 'provisional',
                        basis: {
                            distance_m: 5_000,
                            performed_on: '2026-08-26',
                            activity_id: 42,
                        },
                    },
                }}
                projection={PROJECTION}
            />,
        );

        expect(
            screen.getByText('on track · based on your 5K on aug 26'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'open the run' }),
        ).not.toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('shows nothing about an AI pause, since it renders no narration', () => {
        setMockPage({ aiPaused: true });

        render(
            Race.layout(<Race has_race race={RACE} projection={PROJECTION} />),
        );

        expect(
            screen.queryByText(/catching our breath/),
        ).not.toBeInTheDocument();
    });

    it('leads with the race and its two times, then the edits', () => {
        const { container } = render(
            <Race has_race race={RACE} projection={PROJECTION} />,
        );

        const headings = [
            'plan',
            'Jakarta 10K',
            'your target',
            'supported',
            'edit race',
            'clear race',
        ];
        const text = container.textContent ?? '';
        const positions = headings.map((h) => text.indexOf(h));

        expect(positions.every((p) => p >= 0)).toBe(true);
        expect(positions).toEqual([...positions].sort((a, b) => a - b));
    });

    it('sets the stepping stone under the duel for an unsupported goal, and leaves the target as stated', () => {
        const { container } = render(
            <Race has_race race={UNSUPPORTED_RACE} projection={PROJECTION} />,
        );

        const text = container.textContent ?? '';
        const order = [
            'Jakarta 10K',
            'your target',
            'stepping stone 53:21',
            'edit race',
        ];
        const positions = order.map((h) => text.indexOf(h));

        expect(positions.every((p) => p >= 0)).toBe(true);
        expect(positions).toEqual([...positions].sort((a, b) => a - b));
        expect(screen.getByText('50:00')).toBeInTheDocument();
    });

    it('opens the race form filled in with the stepping stone, and replans through it', async () => {
        render(
            <Race
                has_race
                race={UNSUPPORTED_RACE}
                projection={PROJECTION}
                longest_run={null}
                later_race={null}
            />,
        );

        openRow(/stepping stone/);
        fireEvent.click(screen.getByRole('button', { name: 'aim for 53:21' }));
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(
            await screen.findByRole('button', { name: 'update race' }),
        );
        fireEvent.click(
            await screen.findByRole('button', { name: 'save and replan' }),
        );

        expect(vi.mocked(router.post).mock.calls.at(-1)?.slice(0, 2)).toEqual([
            '/race',
            {
                race_date: RACE.race_date,
                distance_m: 10_000,
                goal_time_sec: 3_201,
                name: 'Jakarta 10K',
                intent: 'update',
            },
        ]);
    });

    it('opens the race form on the day the longest run reaches the race', async () => {
        render(
            <Race
                has_race
                race={UNSUPPORTED_RACE}
                projection={PROJECTION}
                longest_run={SHORT_LONG_RUN}
                later_race={LATER_RACE}
            />,
        );

        openRow(/stepping stone/);
        expect(
            screen.queryByRole('button', { name: 'pick a later race' }),
        ).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'race on jan 10' }));
        expect(await screen.findByLabelText('Race day')).toHaveValue(
            '2027-01-10',
        );

        fireEvent.click(screen.getByRole('button', { name: 'aim for 53:21' }));
        expect(await screen.findByLabelText('Race day')).toHaveValue(
            RACE.race_date,
        );

        fireEvent.click(screen.getByRole('button', { name: 'edit race' }));
        fireEvent.click(screen.getByRole('button', { name: 'edit race' }));
        expect(await screen.findByLabelText('Hours')).toHaveValue(0);
        expect(screen.getByLabelText('Minutes')).toHaveValue(50);
    });

    it('asks for a race day when no date can be offered', async () => {
        render(
            <Race
                has_race
                race={UNSUPPORTED_RACE}
                projection={PROJECTION}
                longest_run={null}
                later_race={null}
            />,
        );

        openRow(/stepping stone/);
        fireEvent.click(
            screen.getByRole('button', { name: 'pick a later race' }),
        );

        const raceDay = await screen.findByLabelText('Race day');
        expect(raceDay).toHaveValue(RACE.race_date);
        expect(raceDay).toHaveFocus();
    });

    it('keeps the placeholder and asks again while the later race is worked out', () => {
        const start = vi.fn();
        const stop = vi.fn();
        vi.mocked(usePoll).mockReturnValue({ start, stop, polling: false });
        const page = (laterRace: LaterRace | 'pending') => (
            <Race
                has_race
                race={UNSUPPORTED_RACE}
                projection={PROJECTION}
                longest_run={SHORT_LONG_RUN}
                later_race={laterRace}
            />
        );

        const { rerender } = render(page('pending'));
        expect(usePoll).toHaveBeenCalledWith(
            1000,
            { only: ['later_race'] },
            { autoStart: false, mode: 'rest' },
        );
        expect(start).toHaveBeenCalledTimes(1);
        expect(
            screen.queryByRole('button', { name: /^race on/ }),
        ).not.toBeInTheDocument();

        stop.mockClear();
        rerender(page(LATER_RACE));
        expect(stop).toHaveBeenCalledTimes(1);
        expect(
            screen.getByRole('button', { name: 'race on jan 10' }),
        ).toBeInTheDocument();
    });

    it('stops asking for a later race that never comes', () => {
        vi.useFakeTimers();
        try {
            const stop = vi.fn();
            vi.mocked(usePoll).mockReturnValue({
                start: vi.fn(),
                stop,
                polling: false,
            });
            render(
                <Race
                    has_race
                    race={UNSUPPORTED_RACE}
                    projection={PROJECTION}
                    longest_run={SHORT_LONG_RUN}
                    later_race="pending"
                />,
            );

            act(() => {
                vi.advanceTimersByTime(119_000);
            });
            expect(stop).not.toHaveBeenCalled();
            act(() => {
                vi.advanceTimersByTime(1_000);
            });
            expect(stop).toHaveBeenCalledTimes(1);
        } finally {
            vi.useRealTimers();
        }
    });

    it.each([
        ['while one is looked for', false, SHORT_LONG_RUN, undefined],
        ['once the athlete keeps the date', true, SHORT_LONG_RUN, null],
        [
            'for a kept date once the longest run gets far enough',
            true,
            null,
            null,
        ],
    ])('offers no later race %s', (_, dateKept, longestRun, laterRace) => {
        render(
            <Race
                has_race
                race={{ ...UNSUPPORTED_RACE, date_kept: dateKept }}
                projection={PROJECTION}
                longest_run={longestRun}
                later_race={laterRace}
            />,
        );

        openRow(/stepping stone/);
        expect(
            screen.queryByRole('button', { name: 'pick a later race' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'aim for 53:21' }),
        ).toBeInTheDocument();
    });

    it('remembers that the athlete keeps the target or the date', () => {
        render(
            <Race
                has_race
                race={UNSUPPORTED_RACE}
                projection={PROJECTION}
                longest_run={SHORT_LONG_RUN}
                later_race={LATER_RACE}
            />,
        );

        openRow(/stepping stone/);
        fireEvent.click(screen.getByRole('button', { name: 'keep 50:00' }));
        expect(router.post).toHaveBeenLastCalledWith(
            '/race/1/kept',
            { kept: 'target' },
            { preserveScroll: true, only: ['race'] },
        );

        fireEvent.click(screen.getByRole('button', { name: 'keep dec 6' }));
        expect(router.post).toHaveBeenLastCalledWith(
            '/race/1/kept',
            { kept: 'date' },
            { preserveScroll: true, only: ['race', 'later_race'] },
        );
    });

    it('shows neither message for a goal on track that the plan gets far enough for', () => {
        render(
            <Race
                has_race
                race={RACE}
                projection={PROJECTION}
                longest_run={null}
                later_race={null}
            />,
        );

        expect(
            screen.queryByText(/stepping stone|longest run/),
        ).not.toBeInTheDocument();
    });

    it('sets the pacing under the goal, above the race edits', () => {
        const { container } = render(
            <Race
                has_race
                race={RACE}
                projection={PROJECTION}
                pacing={{
                    position: -1,
                    editable: true,
                    by_position: TEN_K_PACING,
                }}
            />,
        );

        const text = container.textContent ?? '';
        const positions = ['your target', 'pacing per km', 'edit race'].map(
            (h) => text.indexOf(h),
        );

        expect(positions.every((p) => p >= 0)).toBe(true);
        expect(positions).toEqual([...positions].sort((a, b) => a - b));
        openRow(/pacing per km/);
        expect(screen.getByRole('slider', { name: 'pacing' })).toHaveValue(
            '-1',
        );
    });

    it.each([
        ['opens the pacing on race day', RACE.race_date, 'true'],
        ['keeps the pacing closed on another day', '2026-12-05', 'false'],
    ])('%s, with the stepping stone closed', (_, today, expanded) => {
        setMockPage({ today });
        render(
            <Race
                has_race
                race={UNSUPPORTED_RACE}
                projection={PROJECTION}
                pacing={{
                    position: -1,
                    editable: true,
                    by_position: TEN_K_PACING,
                }}
            />,
        );

        expect(
            screen.getByRole('button', { name: /pacing per km/ }),
        ).toHaveAttribute('aria-expanded', expanded);
        expect(
            screen.getByRole('button', { name: /stepping stone/ }),
        ).toHaveAttribute('aria-expanded', 'false');
    });

    it('draws no pacing card before the pacing arrives', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(
            screen.queryByRole('button', { name: /pacing per km/ }),
        ).not.toBeInTheDocument();
    });

    it('shows no stepping stone for a goal that is not unsupported', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(
            screen.queryByRole('button', { name: /stepping stone/ }),
        ).not.toBeInTheDocument();
    });

    it('asks for a race when none is set', () => {
        render(<Race has_race={false} race={null} projection={null} />);

        expect(
            screen.getByText(/no race yet\. pick one to train for/),
        ).toBeInTheDocument();
        expect(screen.queryByText('your target')).not.toBeInTheDocument();
        expect(screen.queryByText('set your race')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /clear race/i }),
        ).not.toBeInTheDocument();
    });

    it('expands the goal form from "set a race"', async () => {
        render(<Race has_race={false} race={null} projection={null} />);

        const toggle = screen.getByRole('button', { name: 'set a race' });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        fireEvent.click(toggle);

        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(toggle).toHaveAttribute('aria-controls', 'race-goal-form');
        expect(await screen.findByText('set your race')).toBeInTheDocument();
    });

    it('offers to move the race that just closed, asking for its new day, or to add a new one', async () => {
        render(
            <Race
                has_race={false}
                closed_race={{
                    distance_m: 21_100,
                    goal_time_sec: 6_600,
                    name: 'Jakarta Half',
                }}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'set a race' }));
        const day = await screen.findByLabelText<HTMLInputElement>('Race day');
        expect(day.value).toBe('');
        expect(
            screen.getByRole('button', { name: 'update this race' }),
        ).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByLabelText('Name (optional)')).toHaveValue(
            'Jakarta Half',
        );

        fireEvent.change(day, { target: { value: '2099-12-20' } });
        fireEvent.click(screen.getByRole('button', { name: 'update race' }));
        fireEvent.click(
            await screen.findByRole('button', { name: 'save and replan' }),
        );
        expect(router.post).toHaveBeenLastCalledWith(
            '/race',
            {
                race_date: '2099-12-20',
                distance_m: 21_100,
                goal_time_sec: 6_600,
                name: 'Jakarta Half',
                intent: 'update',
            },
            expect.anything(),
        );

        fireEvent.click(screen.getByRole('button', { name: 'add a new race' }));
        expect(
            screen.getByRole('button', { name: 'add race' }),
        ).toBeInTheDocument();
    });

    it('keeps the goal form collapsed until "edit race" opens it', async () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(screen.queryByText('edit your race')).not.toBeInTheDocument();
        const toggle = screen.getByRole('button', { name: 'edit race' });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');

        fireEvent.click(toggle);

        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(await screen.findByText('edit your race')).toBeInTheDocument();
    });

    it('collapses the form again after a successful save', async () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);
        fireEvent.click(screen.getByRole('button', { name: 'edit race' }));

        fireEvent.click(
            await screen.findByRole('button', { name: 'update race' }),
        );
        act(() => {
            vi.mocked(router)
                .post.mock.calls.at(-1)?.[2]
                ?.onSuccess?.({} as never);
        });

        expect(screen.queryByText('edit your race')).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'edit race' }),
        ).toHaveAttribute('aria-expanded', 'false');
    });

    it('keeps what was typed while a rejected save reloads the race', async () => {
        const { rerender } = render(
            <Race has_race race={RACE} projection={PROJECTION} />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'edit race' }));
        fireEvent.change(await screen.findByLabelText('Name (optional)'), {
            target: { value: 'Jakarta 10K, take two' },
        });

        setMockDeferred(['race', 'projection', 'pacing', 'past_races']);
        rerender(<Race has_race />);
        setMockDeferred([]);
        rerender(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(screen.getByLabelText('Name (optional)')).toHaveValue(
            'Jakarta 10K, take two',
        );
    });

    it('opens with a back link to the plan instead of drawing the schedule tabs', () => {
        render(<Race has_race={false} race={null} projection={null} />);

        const back = screen.getByRole('link', { name: 'plan' });
        expect(back).toHaveAttribute('href', '/plan');
        expect(
            back.compareDocumentPosition(
                screen.getByRole('heading', { level: 1 }),
            ),
        ).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
        expect(screen.getAllByRole('link', { name: 'plan' })).toHaveLength(1);
        expect(screen.queryByText('race goal')).not.toBeInTheDocument();
    });

    it('gives clear race a padded hit area', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(screen.getByRole('button', { name: 'clear race' })).toHaveClass(
            'hit-area',
        );
    });

    it('shows the target alone when recent runs support no time yet', () => {
        render(
            <Race
                has_race
                race={{
                    ...RACE,
                    ambition: {
                        ...RACE.ambition,
                        state: 'unknown',
                        supported_time_sec: null,
                        gap_pct: null,
                    },
                }}
                projection={null}
            />,
        );

        expect(
            screen.getByText('not enough recent results to compare yet.'),
        ).toBeInTheDocument();
    });

    it('draws no fitness chart — that block is cut (P26)', () => {
        const { container } = render(
            <Race has_race race={RACE} projection={PROJECTION} />,
        );

        expect(container.querySelector('canvas')).toBeNull();
        expect(screen.queryByText(/CTL|ATL/)).not.toBeInTheDocument();
        expect(screen.queryByText(/^Fitness/i)).not.toBeInTheDocument();
    });

    it('states the gap between the target and the supported time', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(screen.getByText('0:50 behind')).toBeInTheDocument();
    });

    it('asks through a concerned Temari before clearing the race', async () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        fireEvent.click(screen.getByRole('button', { name: 'clear race' }));

        const dialog = await screen.findByRole('dialog');
        expect(
            within(dialog).getByText('clear Jakarta 10K?'),
        ).toBeInTheDocument();
        expect(
            within(dialog).getByText(/steady rhythm with regular deloads/),
        ).toBeInTheDocument();
        expect(dialog.querySelector('svg[data-mascot]')).toHaveAttribute(
            'data-mascot',
            'concerned',
        );
    });

    it('keeps the race when the confirmation is dismissed', async () => {
        const remove = vi.spyOn(router, 'delete').mockImplementation(() => {});
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        fireEvent.click(screen.getByRole('button', { name: 'clear race' }));
        fireEvent.click(
            within(await screen.findByRole('dialog')).getByRole('button', {
                name: 'keep it',
            }),
        );

        await waitFor(() => {
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        });
        expect(remove).not.toHaveBeenCalled();
        remove.mockRestore();
    });

    it('clears through to the race endpoint once confirmed', async () => {
        const remove = vi.spyOn(router, 'delete').mockImplementation(() => {});
        render(
            <Race
                has_race
                race={{ ...RACE, name: null }}
                projection={PROJECTION}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'clear race' }));
        const dialog = await screen.findByRole('dialog');
        expect(
            within(dialog).getByText('clear your race?'),
        ).toBeInTheDocument();
        fireEvent.click(
            within(dialog).getByRole('button', { name: 'clear race' }),
        );

        expect(remove).toHaveBeenCalledWith('/race');
        remove.mockRestore();
    });

    it('draws no outcome card when no race has passed', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(
            screen.queryByText(/how did it go|waiting for you/),
        ).not.toBeInTheDocument();
    });

    it('opens on the race that just passed, asking how it went', () => {
        render(<Race has_race={false} past_races={[PAST_RACE]} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Bandung Half' }),
        ).toBeInTheDocument();
        expect(screen.getByText('how did it go?')).toBeInTheDocument();
        expect(screen.queryByText(/no race yet/)).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: "didn't run" }));

        expect(vi.mocked(router).post.mock.calls.at(-1)?.[0]).toBe(
            '/race/9/outcome',
        );
        expect(
            screen.getByRole('button', { name: 'set a race' }),
        ).toBeInTheDocument();
    });

    it('opens on the last result, with a way to correct it and older races below', () => {
        render(
            <Race
                has_race={false}
                past_races={[
                    {
                        ...PAST_RACE,
                        outcome: {
                            ...PAST_RACE.outcome,
                            state: 'confirmed',
                            finish_time_sec: 6_900,
                        },
                    },
                    {
                        ...PAST_RACE,
                        id: 8,
                        name: 'Bogor 10K',
                        outcome: { ...PAST_RACE.outcome, state: 'did_not_run' },
                    },
                ]}
            />,
        );

        expect(screen.getByText('1:55:00')).toBeInTheDocument();
        expect(screen.getByText('1:40 faster')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'set your next race' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /wrong result\?/ }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /Bogor 10K/ }),
        ).toBeInTheDocument();
    });

    it('keeps a race nobody ran out of the hero', () => {
        render(
            <Race
                has_race={false}
                past_races={[
                    {
                        ...PAST_RACE,
                        outcome: { ...PAST_RACE.outcome, state: 'did_not_run' },
                    },
                ]}
            />,
        );

        expect(screen.getByText(/no race yet/)).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /Bandung Half/ }),
        ).toBeInTheDocument();
    });

    it('leaves past races under the race still to run', () => {
        render(
            <Race
                has_race
                race={RACE}
                projection={PROJECTION}
                past_races={[PAST_RACE]}
            />,
        );

        expect(
            screen.getByRole('heading', { level: 1, name: 'Jakarta 10K' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /Bandung Half/ }),
        ).toHaveAttribute('aria-expanded', 'true');
    });

    it('shows a demo visitor the race demo-blocked modal instead of clearing', async () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) } });
        const remove = vi.spyOn(router, 'delete').mockImplementation(() => {});
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        fireEvent.click(screen.getByRole('button', { name: 'clear race' }));
        fireEvent.click(
            within(await screen.findByRole('dialog')).getByRole('button', {
                name: 'clear race',
            }),
        );

        expect(
            await screen.findByText(RACE_DEMO_BLOCKED.title),
        ).toBeInTheDocument();
        expect(remove).not.toHaveBeenCalled();
        remove.mockRestore();
    });

    it('names the race over its loading shapes while the race is deferred', () => {
        setMockPage({
            activeRace: {
                id: 1,
                race_date: '2026-12-06',
                distance_m: 10_000,
                goal_time_sec: 3_000,
                name: 'Jakarta 10K',
            },
        });
        setMockDeferred(['race', 'projection', 'pacing', 'past_races']);
        render(<Race has_race />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Jakarta 10K' }),
        ).toBeInTheDocument();
        expect(
            screen.getAllByRole('status', { name: 'Loading' }).length,
        ).toBeGreaterThan(0);
        expect(screen.queryByText('edit race')).not.toBeInTheDocument();
    });

    it('shows the no-race state at once, without waiting for the deferred props', () => {
        setMockDeferred(['race', 'projection', 'pacing', 'past_races']);
        render(<Race has_race={false} />);

        expect(screen.getByText('set a race')).toBeInTheDocument();
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });
});

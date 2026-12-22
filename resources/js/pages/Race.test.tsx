import { router } from '@inertiajs/react';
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
import { RaceBodySkeleton } from '@/components/race/RaceSkeleton';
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
        supported_pace_sec_per_km: 305,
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
        supported_pace_sec_per_km: 330,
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
            screen.getByText('based on your 5K on aug 26'),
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
            screen.queryByText(/catching her breath/),
        ).not.toBeInTheDocument();
    });

    it('leads with the duel under a compact header once a race is set', () => {
        const { container } = render(
            <Race has_race race={RACE} projection={PROJECTION} />,
        );

        const headings = [
            'plan',
            'Race',
            'your race.',
            'your target',
            'supported',
            'Jakarta 10K',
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
            'your target',
            'Jakarta 10K',
            'training uses paces you can hold',
            'edit race',
        ];
        const positions = order.map((h) => text.indexOf(h));

        expect(positions.every((p) => p >= 0)).toBe(true);
        expect(positions).toEqual([...positions].sort((a, b) => a - b));
        expect(screen.getByText('53:21')).toBeInTheDocument();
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

        fireEvent.click(
            screen.getByRole('button', { name: 'pick a later race' }),
        );

        const raceDay = await screen.findByLabelText('Race day');
        expect(raceDay).toHaveValue(RACE.race_date);
        expect(raceDay).toHaveFocus();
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
            screen.queryByRole('region', {
                name: /stepping stone|longest run/,
            }),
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
        const positions = ['your target', 'Pacing', 'edit race'].map((h) =>
            text.indexOf(h),
        );

        expect(positions.every((p) => p >= 0)).toBe(true);
        expect(positions).toEqual([...positions].sort((a, b) => a - b));
        expect(screen.getByRole('slider', { name: 'pacing' })).toHaveValue(
            '-1',
        );
    });

    it('draws no pacing card before the pacing arrives', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(
            screen.queryByRole('region', { name: 'pacing' }),
        ).not.toBeInTheDocument();
    });

    it('shows no stepping stone for a goal that is not unsupported', () => {
        render(<Race has_race race={RACE} projection={PROJECTION} />);

        expect(
            screen.queryByRole('region', { name: 'stepping stone' }),
        ).not.toBeInTheDocument();
    });

    it('shows only a short line and a set-a-race button when no race is set', () => {
        render(<Race has_race={false} race={null} projection={null} />);

        expect(
            screen.getByText(/set a race and temari compares your target/),
        ).toBeInTheDocument();
        expect(screen.queryByText('your target')).not.toBeInTheDocument();
        expect(screen.queryByText('Set your race')).not.toBeInTheDocument();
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
        expect(await screen.findByText('Set your race')).toBeInTheDocument();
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

        expect(screen.queryByText('Edit your race')).not.toBeInTheDocument();
        const toggle = screen.getByRole('button', { name: 'edit race' });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');

        fireEvent.click(toggle);

        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(await screen.findByText('Edit your race')).toBeInTheDocument();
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

        expect(screen.queryByText('Edit your race')).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'edit race' }),
        ).toHaveAttribute('aria-expanded', 'false');
    });

    it('opens with a back link to the plan instead of drawing the schedule tabs', () => {
        render(<Race has_race={false} race={null} projection={null} />);

        const back = screen.getByRole('link', { name: 'plan' });
        expect(back).toHaveAttribute('href', '/plan');
        expect(back.compareDocumentPosition(screen.getByText('Race'))).toBe(
            Node.DOCUMENT_POSITION_FOLLOWING,
        );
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
                        supported_pace_sec_per_km: null,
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

    it('draws Temari only as the duel card watermark when a race is set', () => {
        const { container } = render(
            <Race has_race race={RACE} projection={PROJECTION} />,
        );

        const mascots = container.querySelectorAll('svg[data-mascot]');
        expect(mascots).toHaveLength(1);
        expect(mascots[0]).toHaveAttribute('width', '200');
    });

    it('draws no Temari when no race is set', () => {
        const { container } = render(
            <Race has_race={false} race={null} projection={null} />,
        );

        expect(container.querySelector('svg[data-mascot]')).toBeNull();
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
            screen.queryByRole('region', { name: /outcome/ }),
        ).not.toBeInTheDocument();
    });

    it('asks how a passed race went, even with no active race', () => {
        render(
            <Race
                has_race={false}
                race={null}
                projection={null}
                past_races={[PAST_RACE]}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'Bandung Half outcome' }),
        ).toBeInTheDocument();
        fireEvent.click(
            screen.getByRole('button', { name: 'i did not run it' }),
        );

        expect(vi.mocked(router).post.mock.calls.at(-1)?.[0]).toBe(
            '/race/9/outcome',
        );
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

    it('paints the heading and the race skeleton while the race is deferred', () => {
        setMockDeferred(['race', 'projection', 'pacing', 'past_races']);
        const { container } = render(<Race has_race />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'your race.',
        );
        expect(screen.getByRole('link', { name: 'plan' })).toHaveAttribute(
            'href',
            '/plan',
        );
        expect(container.innerHTML).toContain(
            render(<RaceBodySkeleton />).container.innerHTML,
        );
        expect(screen.queryByText('edit race')).not.toBeInTheDocument();
    });

    it('shows the no-race state at once, without waiting for the deferred props', () => {
        setMockDeferred(['race', 'projection', 'pacing', 'past_races']);
        render(<Race has_race={false} />);

        expect(screen.getByText('set a race')).toBeInTheDocument();
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });
});

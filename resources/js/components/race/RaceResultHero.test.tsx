import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { PastRace } from '@/types/inertia';

import { RACE_DEMO_BLOCKED } from '@/lib/raceGoal';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import RaceResultHero, { leadsWithResult } from './RaceResultHero';

preloadIslands(nudgeDialog);

function pastRace(outcome: Partial<PastRace['outcome']> = {}): PastRace {
    return {
        id: 7,
        race_date: '2026-10-04',
        distance_m: 10_000,
        goal_time_sec: 3_000,
        name: 'Jakarta 10K',
        outcome: {
            state: 'pending',
            finish_time_sec: null,
            activity_id: null,
            recorded_at: null,
            suggestion: null,
            ...outcome,
        },
    };
}

const MATCHED = pastRace({
    suggestion: {
        activity_id: 99,
        name: 'Race day',
        distance_m: 10_040,
        elapsed_time_sec: 2_950,
        started_at: '2026-10-04 07:00:00',
    },
});

function show(race: PastRace) {
    return render(
        <RaceResultHero
            race={race}
            action={<button type="button">set your next race</button>}
        />,
    );
}

function lastPost() {
    return vi.mocked(router.post).mock.calls.at(-1)?.slice(0, 2);
}

describe('RaceResultHero', () => {
    it('offers the matched run as the result and saves it on a yes', () => {
        show(MATCHED);

        expect(screen.getByText('is this your race?')).toBeInTheDocument();
        expect(screen.getByText('49:10')).toBeInTheDocument();
        expect(screen.getByText('target 50:00')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'yes, save it' }));

        expect(lastPost()).toEqual([
            '/race/7/outcome',
            { outcome: 'confirmed', activity_id: 99 },
        ]);
    });

    it('asks how it went when no run matches, and takes a typed time', () => {
        show(pastRace());

        expect(screen.getByText('how did it go?')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'yes, save it' }),
        ).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'enter my time' }));
        fireEvent.change(screen.getByLabelText('Finish minutes'), {
            target: { value: '51' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'save time' }));

        expect(lastPost()).toEqual([
            '/race/7/outcome',
            { outcome: 'confirmed', finish_time_sec: 3_060 },
        ]);
    });

    it('takes a race that was not run', () => {
        show(MATCHED);

        fireEvent.click(screen.getByRole('button', { name: "didn't run" }));

        expect(lastPost()).toEqual([
            '/race/7/outcome',
            { outcome: 'did_not_run' },
        ]);
    });

    it.each([
        [2_973, '0:27 faster', 'target 50:00, and you beat it.', 'blazing'],
        [3_000, 'on target', 'target 50:00, and you hit it.', 'blazing'],
        [3_070, '1:10 slower', 'target 50:00. not this time.', 'easy'],
    ])(
        'tells a %i second finish against its target',
        (finish_time_sec, gap, voice, pose) => {
            const { container } = show(
                pastRace({ state: 'confirmed', finish_time_sec }),
            );

            expect(screen.getByText(gap)).toBeInTheDocument();
            expect(screen.getByText(voice)).toBeInTheDocument();
            expect(
                container.querySelector(`[data-mascot="${pose}"]`),
            ).not.toBeNull();
            expect(
                screen.getByRole('button', { name: 'set your next race' }),
            ).toBeInTheDocument();
        },
    );

    it('shows a demo visitor the race demo-blocked modal instead of saving', async () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) } });
        vi.mocked(router.post).mockClear();
        show(MATCHED);

        fireEvent.click(screen.getByRole('button', { name: 'yes, save it' }));

        expect(router.post).not.toHaveBeenCalled();
        expect(
            await screen.findByText(RACE_DEMO_BLOCKED.title),
        ).toBeInTheDocument();
    });
});

describe('leadsWithResult', () => {
    it.each([
        ['a race still to answer for', pastRace(), true],
        [
            'a saved result',
            pastRace({ state: 'confirmed', finish_time_sec: 3_000 }),
            true,
        ],
        ['a race that was not run', pastRace({ state: 'did_not_run' }), false],
        ['a race called off', pastRace({ state: 'cancelled' }), false],
        ['no race', undefined, false],
    ])('for %s', (_, race, expected) => {
        expect(leadsWithResult(race)).toBe(expected);
    });
});

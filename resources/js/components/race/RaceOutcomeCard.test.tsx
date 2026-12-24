import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { PastRace } from '@/types/inertia';

import { RACE_DEMO_BLOCKED } from '@/lib/raceGoal';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import RaceOutcomeCard from './RaceOutcomeCard';

preloadIslands(nudgeDialog);

function pastRace(overrides: Partial<PastRace['outcome']> = {}): PastRace {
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
            ...overrides,
        },
    };
}

function lastPostCall() {
    return vi.mocked(router.post).mock.calls.at(-1);
}

describe('RaceOutcomeCard', () => {
    it('asks neutrally and claims nothing while the outcome is pending', () => {
        render(<RaceOutcomeCard race={pastRace()} />);

        expect(
            screen.getByText('oct 4 · waiting for you to say how it went'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'i did not run it' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'confirm this run' }),
        ).not.toBeInTheDocument();
    });

    it('offers the matched run pre-filled and confirms it by activity', () => {
        render(
            <RaceOutcomeCard
                race={pastRace({
                    suggestion: {
                        activity_id: 99,
                        name: 'Race day',
                        distance_m: 10_040,
                        elapsed_time_sec: 2_950,
                        started_at: '2026-10-04 07:00:00',
                    },
                })}
            />,
        );

        expect(screen.getByText(/10\.04 km/)).toBeInTheDocument();
        expect(screen.getByText(/49:10/)).toBeInTheDocument();

        fireEvent.click(
            screen.getByRole('button', { name: 'confirm this run' }),
        );

        expect(lastPostCall()?.[0]).toBe('/race/7/outcome');
        expect(lastPostCall()?.[1]).toEqual({
            outcome: 'confirmed',
            activity_id: 99,
        });
    });

    it('confirms a typed finish time in seconds', () => {
        render(<RaceOutcomeCard race={pastRace()} />);

        fireEvent.change(screen.getByLabelText('Finish minutes'), {
            target: { value: '51' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'save time' }));

        expect(lastPostCall()?.[1]).toEqual({
            outcome: 'confirmed',
            finish_time_sec: 3_060,
        });
    });

    it('marks did not run', () => {
        render(<RaceOutcomeCard race={pastRace()} />);

        fireEvent.click(
            screen.getByRole('button', { name: 'i did not run it' }),
        );

        expect(lastPostCall()?.[1]).toEqual({ outcome: 'did_not_run' });
    });

    it('keeps a saved result on one row until it is tapped to change it', () => {
        render(
            <RaceOutcomeCard
                race={pastRace({ state: 'confirmed', finish_time_sec: 3_090 })}
            />,
        );

        const row = screen.getByRole('button', { name: /Jakarta 10K 51:30/ });
        expect(row).toHaveTextContent('oct 4 · 1:30 slower');
        expect(
            screen.queryByRole('button', { name: 'i did not run it' }),
        ).not.toBeInTheDocument();

        fireEvent.click(row);

        expect(
            screen.getByRole('button', { name: 'i did not run it' }),
        ).toBeInTheDocument();
    });

    it('closes after a save, even one that repeats the answer', () => {
        render(<RaceOutcomeCard race={pastRace({ state: 'did_not_run' })} />);
        fireEvent.click(screen.getByRole('button', { name: /Jakarta 10K/ }));
        fireEvent.click(
            screen.getByRole('button', { name: 'i did not run it' }),
        );

        act(() => lastPostCall()?.[2]?.onSuccess?.({} as never));

        expect(
            screen.getByRole('button', { name: /Jakarta 10K/ }),
        ).toHaveAttribute('aria-expanded', 'false');
    });

    it('only offers the change when the hero already tells the result', () => {
        render(
            <RaceOutcomeCard
                race={pastRace({ state: 'confirmed', finish_time_sec: 3_090 })}
                correcting
            />,
        );

        expect(
            screen.getByRole('button', { name: /wrong result\?/ }),
        ).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByText(/51:30/)).not.toBeInTheDocument();
    });

    it('uses neutral wording for a race that was not run or called off', () => {
        const { rerender } = render(
            <RaceOutcomeCard race={pastRace({ state: 'did_not_run' })} />,
        );
        expect(
            screen.getByText('oct 4 · marked as not run'),
        ).toBeInTheDocument();

        rerender(<RaceOutcomeCard race={pastRace({ state: 'cancelled' })} />);
        expect(
            screen.getByText('oct 4 · marked as called off'),
        ).toBeInTheDocument();
    });

    it('shows a demo visitor the race demo-blocked modal instead of recording an outcome', async () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) } });
        vi.mocked(router.post).mockClear();
        render(<RaceOutcomeCard race={pastRace()} />);

        fireEvent.click(
            screen.getByRole('button', { name: 'i did not run it' }),
        );

        expect(router.post).not.toHaveBeenCalled();
        expect(
            await screen.findByText(RACE_DEMO_BLOCKED.title),
        ).toBeInTheDocument();
    });
});

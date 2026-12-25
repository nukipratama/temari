import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { PlanRaceCard as PlanRaceCardPayload } from '@/types/inertia';

import { RACE_DEMO_BLOCKED } from '@/lib/raceGoal';
import { nudgeDialog, preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import PlanRaceCard from './PlanRaceCard';

preloadIslands(nudgeDialog);

function card(
    overrides: Partial<PlanRaceCardPayload> = {},
): PlanRaceCardPayload {
    return {
        state: 'ahead',
        race_id: 7,
        race_date: '2026-12-06',
        distance_m: 10_000,
        goal_time_sec: 3_600,
        name: 'City 10K',
        days_to_race: 56,
        finish_time_sec: null,
        ...overrides,
    };
}

const CANDIDATE = {
    activity_id: 99,
    name: 'Morning Run',
    distance_m: 10_080,
    elapsed_time_sec: 3_521,
    started_at: '2026-12-06 06:30:00',
};

function lastPostCall() {
    return vi.mocked(router.post).mock.calls.at(-1);
}

describe('PlanRaceCard', () => {
    it.each([
        [false, 'your long run gets to 7.7 km of the 10 km before race day.'],
        [true, 'your longest run going in is 7.7 km of the 10 km.'],
    ])(
        'says how far the longest run gets short of the race (tapering: %s)',
        (tapering, line) => {
            render(
                <PlanRaceCard
                    card={card()}
                    longestRun={{ km: 7.7, tapering }}
                />,
            );

            expect(screen.getByRole('link')).toHaveTextContent(line);
        },
    );

    it('renders nothing without a race, or for a result the season card states', () => {
        const { container, rerender } = render(<PlanRaceCard card={null} />);
        expect(container).toBeEmptyDOMElement();

        rerender(
            <PlanRaceCard
                card={card({
                    state: 'result_recorded',
                    days_to_race: null,
                    finish_time_sec: 3_521,
                })}
            />,
        );
        expect(container).toBeEmptyDOMElement();
    });

    it('counts a race ahead down in days, links to the race, and adds the supported time once it loads', () => {
        const { rerender } = render(<PlanRaceCard card={card()} />);

        const link = screen.getByRole('link');
        expect(link).toHaveAttribute('href', '/race');
        expect(link).toHaveTextContent('City 10K');
        expect(link).toHaveTextContent('56 days');
        expect(link).toHaveTextContent('dec 6 · 10K · goal 60:00');
        expect(link).not.toHaveTextContent('supported');

        rerender(<PlanRaceCard card={card()} supportedTimeSec={3_730} />);
        expect(screen.getByRole('link')).toHaveTextContent(
            'goal 60:00 · supported 62:10',
        );
    });

    it('names an unnamed race by its distance, once', () => {
        render(<PlanRaceCard card={card({ name: null })} />);

        expect(screen.getByRole('heading')).toHaveTextContent('10K');
        expect(screen.getByRole('link')).toHaveTextContent(
            'dec 6 · goal 60:00',
        );
    });

    it.each([
        ['week', 6, '6 days'],
        ['week', 1, 'tomorrow'],
        ['day', 0, 'today'],
    ] as const)(
        'adds the goal pace in the %s of the race, %i days out',
        (state, days_to_race, countdown) => {
            render(<PlanRaceCard card={card({ state, days_to_race })} />);

            const link = screen.getByRole('link');
            expect(link).toHaveAttribute('href', '/race');
            expect(link).toHaveTextContent(countdown);
            expect(link).toHaveTextContent('goal 60:00 · 6:00/km');
        },
    );

    it('writes times under 100 minutes in minutes and longer ones with hours', () => {
        const { rerender } = render(
            <PlanRaceCard card={card({ goal_time_sec: 5999 })} />,
        );
        expect(screen.getByRole('link')).toHaveTextContent('99:59');

        rerender(
            <PlanRaceCard
                card={card({ distance_m: 21_097, goal_time_sec: 6900 })}
            />,
        );
        expect(screen.getByRole('link')).toHaveTextContent('1:55:00');
    });

    it('holds the result question on a skeleton until the candidate run loads', () => {
        const { container } = render(
            <PlanRaceCard
                card={card({ state: 'result_pending', days_to_race: null })}
            />,
        );

        expect(screen.getByRole('heading')).toHaveTextContent(
            'is this your race?',
        );
        expect(screen.getByText('City 10K · dec 6')).toBeInTheDocument();
        expect(container.querySelector('.skeleton')).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('confirms the matched run through the outcome endpoint', () => {
        render(
            <PlanRaceCard
                card={card({ state: 'result_pending', days_to_race: null })}
                candidate={CANDIDATE}
            />,
        );

        expect(
            screen.getByText('Morning Run · 10.1 km · 58:41'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'pick another' }),
        ).toHaveAttribute('href', '/race');

        fireEvent.click(screen.getByRole('button', { name: 'yes' }));

        expect(lastPostCall()?.[0]).toBe('/race/7/outcome');
        expect(lastPostCall()?.[1]).toEqual({
            outcome: 'confirmed',
            activity_id: 99,
        });
    });

    it('records a race not run through the same endpoint', () => {
        render(
            <PlanRaceCard
                card={card({ state: 'result_pending', days_to_race: null })}
                candidate={CANDIDATE}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: "didn't run" }));

        expect(lastPostCall()?.[0]).toBe('/race/7/outcome');
        expect(lastPostCall()?.[1]).toEqual({ outcome: 'did_not_run' });
    });

    it('asks how it went when no run matches, offering a pick or not run', () => {
        render(
            <PlanRaceCard
                card={card({ state: 'result_pending', days_to_race: null })}
                candidate={null}
            />,
        );

        expect(screen.getByRole('heading')).toHaveTextContent('how did it go?');
        expect(screen.queryByText(/is this your race/)).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'yes' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'pick a run' }),
        ).toHaveAttribute('href', '/race');
        expect(
            screen.getByRole('button', { name: "didn't run" }),
        ).toBeInTheDocument();
    });

    it('disables the answers while a post is in flight', () => {
        render(
            <PlanRaceCard
                card={card({ state: 'result_pending', days_to_race: null })}
                candidate={CANDIDATE}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'yes' }));
        act(() => {
            lastPostCall()?.[2]?.onStart?.({} as never);
        });

        expect(screen.getByRole('button', { name: 'yes' })).toBeDisabled();
        expect(
            screen.getByRole('button', { name: "didn't run" }),
        ).toBeDisabled();

        act(() => {
            lastPostCall()?.[2]?.onFinish?.({} as never);
        });
        expect(screen.getByRole('button', { name: 'yes' })).toBeEnabled();
    });

    it('opens the demo-blocked modal instead of posting for the demo athlete', async () => {
        setMockPage({ auth: { user: makeUser({ is_demo: true }) } });
        vi.mocked(router.post).mockClear();

        render(
            <PlanRaceCard
                card={card({ state: 'result_pending', days_to_race: null })}
                candidate={CANDIDATE}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'yes' }));

        expect(router.post).not.toHaveBeenCalled();
        expect(
            await screen.findByText(RACE_DEMO_BLOCKED.title),
        ).toBeInTheDocument();
    });
});

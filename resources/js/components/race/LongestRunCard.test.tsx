import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { LaterRace, RaceLongestRun } from '@/types/inertia';

import LongestRunCard from './LongestRunCard';

const SHORT: RaceLongestRun = {
    km: 7.7,
    tapering: false,
    kept: false,
};
const LATER: LaterRace = { race_date: '2027-04-04', long_run_km: 10 };

function show(
    longestRun: RaceLongestRun,
    laterRace: LaterRace | null | undefined = LATER,
    distanceM = 10_000,
) {
    const handlers = { onLaterRace: vi.fn(), onKeep: vi.fn() };
    render(
        <LongestRunCard
            longestRun={longestRun}
            laterRace={laterRace}
            race={{ race_date: '2027-02-28', distance_m: distanceM }}
            {...handlers}
        />,
    );

    return handlers;
}

describe('LongestRunCard', () => {
    it('says how far the long run gets, why, and the race day that closes the gap', () => {
        show(SHORT);

        expect(
            screen.getByRole('region', { name: 'longest run before race day' }),
        ).toHaveTextContent('7.7 kmof 10 km');
        expect(
            screen.getByText(
                'long runs grow at most 10% at a time, so yours gets to 7.7 km before race day. a race on apr 4 leaves time to reach 10 km.',
            ),
        ).toBeInTheDocument();
    });

    it('offers that race day, or keeping this one', () => {
        const { onLaterRace, onKeep } = show(SHORT);

        fireEvent.click(screen.getByRole('button', { name: 'race on apr 4' }));
        fireEvent.click(screen.getByRole('button', { name: 'keep feb 28' }));

        expect(onLaterRace).toHaveBeenCalledExactlyOnceWith('2027-04-04');
        expect(onKeep).toHaveBeenCalledOnce();
    });

    it('says it is too late to add more once the taper has started', () => {
        show({ ...SHORT, tapering: true });

        expect(
            screen.getByText(
                /^your longest run going in is 7\.7 km\. it's too late to add more safely, so start easy\. a race on apr 4/,
            ),
        ).toBeInTheDocument();
    });

    it('holds the space of the offer while a later race is looked for', () => {
        const { container } = render(
            <LongestRunCard
                longestRun={SHORT}
                laterRace={undefined}
                race={{ race_date: '2027-02-28', distance_m: 10_000 }}
                onLaterRace={vi.fn()}
                onKeep={vi.fn()}
            />,
        );

        expect(container.querySelector('.skeleton')).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('keeps the figure and offers nothing without a later race', () => {
        show({ ...SHORT, kept: true }, null, 21_097);

        expect(screen.getByText('of 21.1 km')).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(screen.queryByText(/leaves time/)).not.toBeInTheDocument();
    });
});

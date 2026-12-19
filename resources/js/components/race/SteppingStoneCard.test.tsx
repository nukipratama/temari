import type { ComponentProps } from 'react';

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type { RaceAmbition, RaceAmbitionState } from '@/types/inertia';

import SteppingStoneCard from './SteppingStoneCard';

const UNSUPPORTED: RaceAmbition = {
    state: 'unsupported',
    target_time_sec: 3_000,
    target_pace_sec_per_km: 300,
    supported_time_sec: 3_300,
    supported_pace_sec_per_km: 330,
    prescribed_time_sec: 3_300,
    gap_pct: 9.1,
    evidence_confidence: 'confirmed',
    basis: null,
    stepping_stone_time_sec: 3_201,
    stepping_stone_pace_sec_per_km: 320,
};

function show(props: Partial<ComponentProps<typeof SteppingStoneCard>> = {}) {
    const handlers = { onAim: vi.fn(), onKeep: vi.fn(), onLaterRace: vi.fn() };
    const view = render(
        <SteppingStoneCard
            ambition={UNSUPPORTED}
            settled={false}
            {...handlers}
            {...props}
        />,
    );

    return { ...view, ...handlers };
}

describe('SteppingStoneCard', () => {
    it('says an unsupported goal trains at paces in reach and still races the target', () => {
        show();

        expect(
            screen.getByRole('region', { name: 'stepping stone' }),
        ).toBeInTheDocument();
        expect(screen.getByText('53:21')).toBeInTheDocument();
        expect(screen.getByText('5:20/km')).toBeInTheDocument();
        expect(
            screen.getByText(
                'training uses paces you can hold, with race-pace work at this pace. race day still runs at your 50:00, unless you change it.',
            ),
        ).toBeInTheDocument();
    });

    it('offers the stepping stone as the target, a later race, or keeping the target', () => {
        const { onAim, onLaterRace, onKeep } = show();

        fireEvent.click(screen.getByRole('button', { name: 'aim for 53:21' }));
        fireEvent.click(
            screen.getByRole('button', { name: 'pick a later race' }),
        );
        fireEvent.click(screen.getByRole('button', { name: 'keep 50:00' }));

        expect(onAim).toHaveBeenCalledExactlyOnceWith(3_201);
        expect(onLaterRace).toHaveBeenCalledOnce();
        expect(onKeep).toHaveBeenCalledOnce();
    });

    it('leaves the later race out when another card offers one', () => {
        show({ onLaterRace: undefined });

        expect(
            screen.queryByRole('button', { name: 'pick a later race' }),
        ).not.toBeInTheDocument();
        expect(screen.getAllByRole('button')).toHaveLength(2);
    });

    it('states the facts without the offer once it is settled', () => {
        show({ settled: true });

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(
            screen.getByText(/race day still runs at your 50:00\.$/),
        ).toBeInTheDocument();
    });

    it('tells an ambitious goal its race-pace work runs here, and offers nothing', () => {
        show({ ambition: { ...UNSUPPORTED, state: 'ambitious' } });

        expect(
            screen.getByText(
                '3% faster than your supported time: where your race-pace work runs.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it.each<RaceAmbitionState>(['on_track', 'low_evidence', 'unknown'])(
        'renders nothing for a %s goal',
        (state) => {
            const { container } = show({
                ambition: {
                    ...UNSUPPORTED,
                    state,
                    stepping_stone_time_sec: null,
                    stepping_stone_pace_sec_per_km: null,
                },
            });

            expect(container).toBeEmptyDOMElement();
        },
    );
});

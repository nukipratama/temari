import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PastYouCard, { type PastYouMatch } from './PastYouCard';

function match(overrides: Partial<PastYouMatch> = {}): PastYouMatch {
    return {
        days_ago: 21,
        pace: { seconds_per_km: 47, relation: 'faster' },
        time: { seconds: 112, relation: 'faster' },
        hr: { bpm: 6, relation: 'lower' },
        direction: 'better',
        past_km: 10.4,
        past_activity_id: 42,
        past_name: 'Morning easy',
        effort: 'easy',
        duel: null,
        ...overrides,
    };
}

function duel(
    overrides: Partial<PastYouMatch['duel']> = {},
): NonNullable<PastYouMatch['duel']> {
    return {
        gaps: [
            { km: 1, gap_sec: -6, label: '−0:06' },
            { km: 2, gap_sec: 9, label: '+0:09' },
        ],
        net_gap_sec: 3,
        net_label: '+0:03',
        compared_km: 2,
        footnote: null,
        ...overrides,
    };
}

describe('PastYouCard', () => {
    it('opens on arrival and links nowhere as a sample', () => {
        render(<PastYouCard match={match({ duel: duel() })} sample />);

        expect(screen.getByText('Km by km')).toBeVisible();
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('renders nothing when there is no match', () => {
        const { container } = render(<PastYouCard match={null} />);
        expect(container).toBeEmptyDOMElement();
    });

    it('puts the pace gap and the run it beat on one row, the rest behind a tap', () => {
        render(<PastYouCard match={match({ duel: duel() })} />);

        const row = screen.getByRole('button', {
            name: '47 sec/km faster than the same 10.4 km, 21 days ago',
        });
        expect(screen.getByText('Km by km')).not.toBeVisible();

        fireEvent.click(row);

        expect(screen.getByText('Km by km')).toBeVisible();
    });

    it.each([
        ['faster and better', 'faster', 'better', true],
        ['faster at a higher effort', 'faster', 'worse', false],
        ['slower', 'slower', 'worse', false],
        ['level', 'same', 'flat', false],
    ] as const)(
        'keeps lime for a run that won: %s',
        (_, relation, direction, lime) => {
            render(
                <PastYouCard
                    match={match({
                        pace: { seconds_per_km: 12, relation },
                        direction,
                    })}
                />,
            );

            expect(
                screen.getByRole('button').classList.contains('bg-horizon'),
            ).toBe(lime);
        },
    );

    it('says slower purely from the relation word, never a recomputed sign', () => {
        render(
            <PastYouCard
                match={match({
                    pace: { seconds_per_km: 12, relation: 'slower' },
                    time: { seconds: 28, relation: 'slower' },
                })}
            />,
        );
        expect(screen.getByText('12 sec/km slower')).toBeInTheDocument();
    });

    it('reads "Dead even" for a same-pace relation', () => {
        render(
            <PastYouCard
                match={match({
                    pace: { seconds_per_km: 2, relation: 'same' },
                })}
            />,
        );
        expect(screen.getByText('dead even')).toBeInTheDocument();
        expect(screen.queryByText(/sec\/km/)).not.toBeInTheDocument();
    });

    it('links to the matched run by name', () => {
        const { rerender } = render(<PastYouCard match={match()} />);
        fireEvent.click(screen.getByRole('button'));

        expect(
            screen.getByRole('link', { name: 'view Morning easy' }),
        ).toHaveAttribute('href', '/activities/42');

        rerender(<PastYouCard match={match({ past_name: null })} />);
        expect(screen.getByRole('link', { name: 'view that run' })).toHaveClass(
            'hit-area',
        );
    });

    it('tones a lower heart rate as good and a higher one as a warning', () => {
        const { unmount } = render(<PastYouCard match={match()} />);
        expect(screen.getByText('6 bpm lower')).toHaveClass('text-leaf-ink');
        unmount();

        render(
            <PastYouCard
                match={match({ hr: { bpm: 4, relation: 'higher' } })}
            />,
        );
        expect(screen.getByText('4 bpm higher')).toHaveClass('text-citrus-ink');
    });

    it('calls an unchanged heart rate "the same", neither good nor bad', () => {
        render(
            <PastYouCard match={match({ hr: { bpm: 0, relation: 'same' } })} />,
        );
        expect(screen.getByText('0 bpm the same')).toHaveClass('text-text-2');
    });

    it('omits the heart-rate delta when either run had no HR', () => {
        render(<PastYouCard match={match({ hr: null })} />);
        expect(screen.queryByText('heart rate')).not.toBeInTheDocument();
    });

    it('shows what the pace gap was worth over the whole distance', () => {
        render(<PastYouCard match={match()} />);
        expect(screen.getByText('over the distance')).toBeInTheDocument();
        expect(screen.getByText(/quicker/)).toBeInTheDocument();
    });

    it('omits the time delta when the two runs finished level', () => {
        render(
            <PastYouCard
                match={match({ time: { seconds: 0, relation: 'same' } })}
            />,
        );
        expect(screen.queryByText('over the distance')).not.toBeInTheDocument();
    });

    it('marks a slower finish over the same distance', () => {
        render(
            <PastYouCard
                match={match({ time: { seconds: 90, relation: 'slower' } })}
            />,
        );
        expect(screen.getByText(/slower/)).toHaveClass('text-citrus-ink');
    });

    it('renders the mixed case: slower pace against a lower heart rate (run 652)', () => {
        render(
            <PastYouCard
                match={match({
                    pace: { seconds_per_km: 13, relation: 'slower' },
                    time: { seconds: 33, relation: 'slower' },
                    hr: { bpm: 16, relation: 'lower' },
                    direction: 'worse',
                })}
            />,
        );
        expect(screen.getByText('13 sec/km slower')).toBeInTheDocument();
        expect(screen.getByText('16 bpm lower')).toHaveClass('text-leaf-ink');
    });

    it('renders the mixed case: slower pace against a lower heart rate (run 648)', () => {
        render(
            <PastYouCard
                match={match({
                    pace: { seconds_per_km: 43.1, relation: 'slower' },
                    time: { seconds: 120, relation: 'slower' },
                    hr: { bpm: 16, relation: 'lower' },
                    direction: 'worse',
                })}
            />,
        );
        expect(screen.getByText('43 sec/km slower')).toBeInTheDocument();
        expect(screen.getByText('16 bpm lower')).toHaveClass('text-leaf-ink');
    });

    it('renders no duel section when the past run has no comparable splits', () => {
        render(<PastYouCard match={match({ duel: null })} />);
        expect(screen.queryByText('Km by km')).not.toBeInTheDocument();
    });

    it('renders a signed gap per compared km, tinting ahead leaf and behind ember', () => {
        render(<PastYouCard match={match({ duel: duel() })} />);
        expect(screen.getByText('Km by km')).toBeInTheDocument();
        expect(screen.getByText('−0:06')).toHaveClass('text-leaf-ink');
        expect(screen.getByText('+0:09')).toHaveClass('text-ember-ink');
    });

    it('shows the net gap and the compared distance in the footer', () => {
        render(<PastYouCard match={match({ duel: duel() })} />);
        expect(screen.getByText('Net over 2 km')).toBeInTheDocument();
        expect(screen.getByText('+0:03')).toHaveClass('text-ember-ink');
    });

    it('reads "even" neutrally for a dead-even km', () => {
        render(
            <PastYouCard
                match={match({
                    duel: duel({
                        gaps: [{ km: 1, gap_sec: 0, label: 'even' }],
                    }),
                })}
            />,
        );
        expect(screen.getByText('even')).toHaveClass('text-text-2');
    });

    it('shows the remainder footnote when the runs cover different distances', () => {
        render(
            <PastYouCard
                match={match({
                    duel: duel({ footnote: "+0.4 km past you didn't run" }),
                })}
            />,
        );
        expect(
            screen.getByText("+0.4 km past you didn't run"),
        ).toBeInTheDocument();
    });
});

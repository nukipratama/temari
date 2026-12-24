import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { defined } from '@/test/defined';

import SeasonGoalsRow, { type SeasonGoal } from './SeasonGoalsRow';

function goal(overrides: Partial<SeasonGoal> = {}): SeasonGoal {
    return {
        id: 1,
        title: 'Complete your planned sessions',
        current: 23,
        target: 72,
        unit: 'sessions',
        is_completed: false,
        ...overrides,
    };
}

const LONG_RUN = goal({
    id: 2,
    title: "Run this season's longest long run",
    current: 10.4,
    target: 12,
    unit: 'km',
});

const REST_MET = goal({
    id: 3,
    title: 'Honor your rest days',
    current: 28,
    target: 28,
    unit: 'days',
    is_completed: true,
});

describe('SeasonGoalsRow', () => {
    it('names the unfinished goal closest to done, with its progress', () => {
        render(<SeasonGoalsRow goals={[goal(), LONG_RUN, REST_MET]} />);

        expect(screen.getByRole('button')).toHaveTextContent(
            /^season goalsRun this season's longest long run86%$/,
        );
    });

    it('names the first of two goals equally close', () => {
        render(
            <SeasonGoalsRow
                goals={[
                    goal({ current: 5, target: 10 }),
                    { ...LONG_RUN, current: 6, target: 12 },
                ]}
            />,
        );

        expect(screen.getByRole('button')).toHaveTextContent(
            'Complete your planned sessions',
        );
    });

    it('opens every goal in the order it was given, with the met ones marked', () => {
        render(<SeasonGoalsRow goals={[goal(), LONG_RUN, REST_MET]} />);
        expect(screen.queryByRole('list')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button'));

        const rows = screen.getAllByRole('listitem');
        expect(rows.map((row) => row.textContent)).toEqual([
            'Complete your planned sessions23 / 72 sessions',
            "Run this season's longest long run10.4 / 12 km",
            'Honor your rest days28 / 28 days',
        ]);
        expect(
            within(defined(rows[2])).getByLabelText('met'),
        ).toBeInTheDocument();
        expect(screen.getAllByLabelText('met')).toHaveLength(1);
    });

    it('says when every goal is met', () => {
        render(<SeasonGoalsRow goals={[REST_MET, { ...REST_MET, id: 4 }]} />);

        expect(screen.getByRole('button')).toHaveTextContent(
            /^season goalsevery one met2 \/ 2$/,
        );
    });

    it('never calls an open goal 100%', () => {
        render(<SeasonGoalsRow goals={[{ ...LONG_RUN, current: 11.97 }]} />);

        const row = screen.getByRole('button');
        expect(row).toHaveTextContent('99%');
        fireEvent.click(row);
        expect(screen.getByRole('listitem')).toHaveTextContent('11.9 / 12 km');
    });

    it('shows a whole percentage exactly', () => {
        render(<SeasonGoalsRow goals={[goal({ current: 29, target: 50 })]} />);

        expect(screen.getByRole('button')).toHaveTextContent('58%');
    });

    it('draws nothing for a season without goals', () => {
        const { container } = render(<SeasonGoalsRow goals={[]} />);

        expect(container).toBeEmptyDOMElement();
    });
});

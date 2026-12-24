import { fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';

import { type TrainingPreferences } from '@/lib/settingsDraft';
import { defined } from '@/test/defined';

import TrainingPreferencesCard, {
    trainingSummary,
} from './TrainingPreferencesCard';

const EMPTY: TrainingPreferences = {
    experience_level: null,
    sessions_per_week: null,
    run_days: null,
    long_run_day: null,
};

const SET: TrainingPreferences = {
    experience_level: 'experienced',
    sessions_per_week: 5,
    run_days: [0, 1, 3, 5, 6],
    long_run_day: 6,
};

function renderCard(initial: TrainingPreferences) {
    const onChange = vi.fn();
    function Harness() {
        const [value, setValue] = useState(initial);

        return (
            <TrainingPreferencesCard
                value={value}
                onChange={(next) => {
                    onChange(next);
                    setValue(next);
                }}
            />
        );
    }
    render(<Harness />);

    return onChange;
}

const tap = (name: string) =>
    fireEvent.click(defined(screen.getAllByRole('button', { name })[0]));

describe('trainingSummary', () => {
    it.each([
        [SET, '5x a week · long run Sunday'],
        [{ ...SET, long_run_day: null }, '5x a week'],
        [EMPTY, 'temari picks your days'],
    ])('says what is saved', (training, summary) => {
        expect(trainingSummary(training)).toBe(summary);
    });
});

describe('TrainingPreferencesCard', () => {
    it('shows every current preference as picked', () => {
        renderCard(SET);

        for (const name of ['experienced', '5x']) {
            expect(screen.getByRole('button', { name })).toHaveAttribute(
                'aria-pressed',
                'true',
            );
        }
    });

    it('says the experience level only sets the first weeks', () => {
        renderCard(EMPTY);

        expect(
            screen.getByText(
                'only sets your first weeks, then your runs take over.',
            ),
        ).toBeInTheDocument();
    });

    it('asks how often before it takes any days', () => {
        renderCard(EMPTY);

        expect(screen.getByRole('button', { name: 'Mon' })).toBeDisabled();
        expect(
            screen.getByText('pick how many times a week first.'),
        ).toBeInTheDocument();

        tap('3x');
        expect(screen.getByRole('button', { name: 'Mon' })).toBeEnabled();
        expect(
            screen.getByText('pick 3, or leave them empty and temari picks.'),
        ).toBeInTheDocument();
    });

    it('takes no more days than runs a week', () => {
        renderCard(SET);

        expect(screen.getByRole('button', { name: 'Wed' })).toBeDisabled();
    });

    it('asks for the long run only once there are days', () => {
        renderCard({ ...SET, run_days: null, long_run_day: null });
        expect(
            screen.queryByText("which one's the long run?"),
        ).not.toBeInTheDocument();

        tap('Mon');
        expect(
            screen.getByText("which one's the long run?"),
        ).toBeInTheDocument();
    });

    it('keeps the long run when another day is swapped', () => {
        const onChange = renderCard(SET);

        tap('Mon');
        tap('Wed');

        expect(onChange).toHaveBeenLastCalledWith({
            ...SET,
            run_days: [1, 2, 3, 5, 6],
        });
    });

    it('drops the long run with its day, and says how many are missing', () => {
        const onChange = renderCard(SET);

        tap('Sun');

        expect(onChange).toHaveBeenCalledWith({
            ...SET,
            run_days: [0, 1, 3, 5],
            long_run_day: null,
        });
        expect(
            screen.getByText('pick 1 more day to match 5x a week'),
        ).toHaveClass('text-ember-ink');
        expect(screen.getAllByRole('button', { name: 'Sun' })).toHaveLength(1);
    });

    it('keeps the days when the count goes down, and asks to take some away', () => {
        const onChange = renderCard(SET);

        tap('3x');

        expect(onChange).toHaveBeenCalledWith({ ...SET, sessions_per_week: 3 });
        expect(
            screen.getByText('take 2 days away to match 3x a week'),
        ).toBeInTheDocument();
    });

    it('keeps all six days when six runs a week become three', () => {
        const six = {
            ...SET,
            sessions_per_week: 6,
            run_days: [0, 1, 2, 3, 5, 6],
        };
        const onChange = renderCard(six);

        tap('3x');

        expect(onChange).toHaveBeenCalledWith({ ...six, sessions_per_week: 3 });
        expect(
            screen.getByText('take 3 days away to match 3x a week'),
        ).toBeInTheDocument();
    });

    it('asks for a new long run when its day is taken away, until one is picked', () => {
        const onChange = renderCard(SET);

        tap('4x');
        expect(
            screen.queryByText('pick the long run day'),
        ).not.toBeInTheDocument();

        tap('Sun');
        expect(onChange).toHaveBeenLastCalledWith({
            ...SET,
            sessions_per_week: 4,
            run_days: [0, 1, 3, 5],
            long_run_day: null,
        });
        expect(screen.getByText('pick the long run day')).toHaveClass(
            'text-ember-ink',
        );

        fireEvent.click(
            defined(screen.getAllByRole('button', { name: 'Sat' })[1]),
        );
        expect(
            screen.queryByText('pick the long run day'),
        ).not.toBeInTheDocument();
    });

    it('moves the long run', () => {
        const onChange = renderCard(SET);

        fireEvent.click(
            defined(screen.getAllByRole('button', { name: /Sat/ })[1]),
        );

        expect(onChange).toHaveBeenCalledWith({ ...SET, long_run_day: 5 });
    });

    it('unpicks the experience level on a second tap', () => {
        const onChange = renderCard(SET);

        tap('experienced');
        expect(onChange).toHaveBeenLastCalledWith({
            ...SET,
            experience_level: null,
        });

        tap('new to running');
        expect(onChange).toHaveBeenLastCalledWith({
            ...SET,
            experience_level: 'new_to_running',
        });
    });
});

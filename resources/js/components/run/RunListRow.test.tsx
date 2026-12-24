import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { ActivityDetail } from '@/types/inertia';

import { defined } from '@/test/defined';

import RunListRow from './RunListRow';

function detail(overrides: Partial<ActivityDetail> = {}): ActivityDetail {
    return {
        id: 1,
        activity_id: 99,
        name: 'Morning Run',
        start_date_local: '2026-05-10T07:00:00',
        distance: 10000,
        elapsed_time: 3600,
        average_heartrate: 150,
        trimp_edwards: 70,
        effort: 'easy',
        location_name:
            'Gelora Bung Karno, Jakarta Pusat, DKI Jakarta, Indonesia',
        ...overrides,
    };
}

const place = () => document.querySelector('[data-run-place]');
const dayTile = () =>
    defined(document.querySelector<HTMLElement>('[data-effort]'));

describe('RunListRow', () => {
    it.each([
        [true, 'true'],
        [false, 'false'],
        [undefined, undefined],
    ])(
        'tells the run skeleton whether effort is saved (%s)',
        (saved, attribute) => {
            render(
                <RunListRow detail={detail({ has_perceived_effort: saved })} />,
            );

            expect(screen.getByRole('link').dataset.effortSaved).toBe(
                attribute,
            );
        },
    );

    it('reads as the day, the name and km, the place, the effort and the pace', () => {
        render(<RunListRow detail={detail()} />);

        expect(
            screen.getByRole('link', {
                name: 'sun 10 Morning Run 10.0 km Gelora Bung Karno easy · 6:00/km',
            }),
        ).toHaveAttribute('href', '/activities/99');
    });

    it('marks itself as the morph source for its run, unnamed until a transition starts', () => {
        render(<RunListRow detail={detail({ activity_id: 7 })} />);
        const link = screen.getByRole('link');

        expect(link.dataset.runMorph).toBe('7');
        expect(link.style.getPropertyValue('view-transition-name')).toBe('');
    });

    it('shows the most local part of the place and keeps the whole of it as a title', () => {
        render(<RunListRow detail={detail()} />);

        expect(place()).toHaveTextContent(/^Gelora Bung Karno$/);
        expect(place()).toHaveAttribute(
            'title',
            'Gelora Bung Karno, Jakarta Pusat, DKI Jakarta, Indonesia',
        );
    });

    it('cuts a long place and a long name short instead of taking a third line', () => {
        const long = 'Taman Hutan Raya Insinyur Haji Djuanda';
        render(
            <RunListRow
                detail={detail({
                    location_name: long,
                    name: 'Long '.repeat(20),
                })}
            />,
        );

        expect(screen.getByText(long)).toHaveClass('truncate');
        expect(screen.getByText(/^Long Long/)).toHaveClass('truncate');
    });

    it.each([null, undefined, ''])(
        'says so when the run has no place (%s)',
        (location_name) => {
            render(<RunListRow detail={detail({ location_name })} />);

            expect(place()).toBeNull();
            expect(screen.getByText('no place')).toBeInTheDocument();
        },
    );

    it.each([
        ['easy', 'bg-leaf-deep', 'text-leaf-ink', 'easy'],
        ['steady', 'bg-citrus', 'text-citrus-ink', 'steady'],
        ['hard', 'bg-ember-deep', 'text-ember-ink', 'hard'],
        [undefined, 'bg-sky-2', 'text-foreground', 'unscored'],
    ] as const)(
        'paints the day of a %s run and names its effort in words',
        (effort, block, ink, word) => {
            render(<RunListRow detail={detail({ effort })} />);

            expect(dayTile()).toHaveClass(block);
            expect(screen.getByText(word)).toHaveClass(ink);
        },
    );

    it('keeps the recorded day when it arrives with a UTC Z', () => {
        render(
            <RunListRow
                detail={detail({
                    start_date_local: '2026-06-09T00:12:54.000000Z',
                })}
            />,
        );

        expect(dayTile()).toHaveTextContent('tue 9');
    });

    it('stands in for a missing name, date, distance and pace', () => {
        render(
            <RunListRow
                detail={detail({
                    name: null,
                    start_date_local: null,
                    distance: null,
                    elapsed_time: null,
                })}
            />,
        );

        expect(screen.getByText('run')).toBeInTheDocument();
        expect(dayTile()).toHaveTextContent('—');
        expect(
            screen.getByText('—', { selector: '.type-title' }),
        ).toBeVisible();
        expect(screen.queryByText(/\/km/)).not.toBeInTheDocument();
    });

    it('gives the pace up on the narrowest phones, so the place keeps its room', () => {
        render(<RunListRow detail={detail()} />);

        expect(screen.getByText(/6:00\/km/)).toHaveClass('max-[359px]:hidden');
    });
});

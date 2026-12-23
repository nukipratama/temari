import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { StreamSummaryPerKm } from '@/types/inertia';

import { defined } from '@/test/defined';

import SplitsChart from './SplitsChart';

const rows: StreamSummaryPerKm[] = [
    { km: 1, pace: '5:10', avg_hr: 144, avg_cadence_spm: 172 },
    { km: 2, pace: '4:40', avg_hr: 152, avg_cadence_spm: 175 },
    { km: 3, pace: '4:55', avg_hr: 158, avg_cadence_spm: 176 },
];

function openDetails() {
    fireEvent.click(screen.getByRole('button', { name: 'read more' }));
}

const kmBars = () => screen.getAllByRole('button', { name: /^Km / });

describe('SplitsChart', () => {
    it('draws one bar per km with its pace above it', () => {
        render(<SplitsChart rows={rows} />);

        expect(
            screen.getByRole('heading', { level: 2, name: 'splits' }),
        ).toBeInTheDocument();
        expect(kmBars().map((bar) => bar.textContent)).toEqual([
            '5:101',
            '4:402',
            '4:553',
        ]);
    });

    it('keeps how to read the bars, the fastest km and the heart rate behind read more', () => {
        const { container } = render(<SplitsChart rows={rows} />);
        expect(screen.queryByText('taller is faster')).toBeNull();
        expect(container.querySelector('polyline')).toBeNull();

        openDetails();

        expect(screen.getByText('taller is faster')).toBeInTheDocument();
        expect(
            screen.getByText('km 2 was fastest, 4:40/km at 152 bpm'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('heart rate, 144 to 158 bpm'),
        ).toBeInTheDocument();
        expect(container.querySelector('polyline')).not.toBeNull();
    });

    it('stars one km when two tie for fastest', () => {
        const { container } = render(
            <SplitsChart
                rows={[
                    { km: 1, pace: '5:00' },
                    { km: 2, pace: '5:00' },
                    { km: 3, pace: '5:20' },
                ]}
            />,
        );

        expect(container.querySelectorAll('[data-icon="Star"]')).toHaveLength(
            1,
        );
    });

    it('counts the axis in fives and drops the paces on a long run', () => {
        render(
            <SplitsChart
                rows={Array.from({ length: 42 }, (_, i) => ({
                    km: i + 1,
                    pace: '6:00',
                }))}
            />,
        );

        const bars = kmBars();
        expect(bars[3]).toHaveTextContent(/^6:00$/);
        expect(bars[4]).toHaveTextContent(/^6:005$/);
        expect(within(defined(bars[4])).getByText('6:00')).toHaveClass(
            'hidden',
        );
    });

    it('reveals a split’s numbers on tap and dims the other bars', () => {
        render(<SplitsChart rows={rows} />);
        fireEvent.click(
            screen.getByRole('button', { name: 'Km 1, 5:10 pace' }),
        );

        expect(screen.getByRole('status')).toHaveTextContent('5:10/km');
        expect(screen.getByRole('status')).toHaveTextContent('♡ 144 · 172 spm');
        expect(document.querySelectorAll('.opacity-40').length).toBeGreaterThan(
            0,
        );
    });

    it('clears the tooltip on a second tap of the same bar', () => {
        render(<SplitsChart rows={rows} />);
        const bar = screen.getByRole('button', { name: 'Km 1, 5:10 pace' });
        fireEvent.click(bar);
        fireEvent.click(bar);
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('moves the tooltip to another bar rather than closing it', () => {
        render(<SplitsChart rows={rows} />);
        fireEvent.click(
            screen.getByRole('button', { name: 'Km 1, 5:10 pace' }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'Km 3, 4:55 pace' }),
        );
        expect(screen.getByRole('status')).toHaveTextContent('4:55/km');
    });

    it('dashes readings the split does not carry', () => {
        render(<SplitsChart rows={[{ km: 1, pace: '5:10' }]} />);
        fireEvent.click(
            screen.getByRole('button', { name: 'Km 1, 5:10 pace' }),
        );
        expect(screen.getByRole('status')).toHaveTextContent('♡ — · — spm');
    });

    it('appends the trailing partial as a dashed, unranked bar', () => {
        const { container } = render(
            <SplitsChart
                rows={rows}
                partial={{ distance_m: 400, pace: '4:31' }}
            />,
        );
        expect(kmBars()).toHaveLength(4);
        expect(screen.getByText('0.4')).toBeInTheDocument();
        expect(container.querySelector('.border-dashed')).not.toBeNull();
        // The remainder never wins "fastest" even at a quicker normalized pace.
        openDetails();
        expect(screen.getByText(/^km 2 was fastest/)).toBeInTheDocument();
    });

    it('fills the slower kms with the ground-reactive muted surface and keeps the fastest on horizon', () => {
        render(<SplitsChart rows={rows} />);
        const fill = (name: string) =>
            screen.getByRole('button', { name }).querySelector('div');

        const slower = fill('Km 1, 5:10 pace');
        expect(slower).toHaveClass('bg-muted');
        expect(slower).not.toHaveClass('bg-sky-2');
        expect(fill('Km 2, 4:40 pace')).toHaveClass('bg-horizon');
    });

    it('draws no heart-rate trace for a run without one', () => {
        const { container } = render(
            <SplitsChart
                rows={[
                    { km: 1, pace: '5:10' },
                    { km: 2, pace: '5:00' },
                ]}
            />,
        );
        openDetails();
        expect(container.querySelector('polyline')).toBeNull();
    });

    it('renders a partial-only run with no fastest-km callout', () => {
        render(
            <SplitsChart
                rows={[]}
                partial={{ distance_m: 800, pace: '5:00' }}
            />,
        );
        expect(screen.getByText('0.8')).toBeInTheDocument();
        openDetails();
        expect(screen.queryByText(/was fastest/)).not.toBeInTheDocument();
    });

    it('colours each km by what its seconds cost and states the run’s spend', () => {
        const { container } = render(
            <SplitsChart
                rows={rows}
                hardMinutes={{
                    minutes: 12.4,
                    hr_only_minutes: 12.4,
                    easy_ceiling_sec_per_km: 330,
                    per_km: [
                        {
                            km: 1,
                            easy_sec: 310,
                            high_hr_easy_pace_sec: 0,
                            hard_sec: 0,
                        },
                        {
                            km: 2,
                            easy_sec: 80,
                            high_hr_easy_pace_sec: 0,
                            hard_sec: 200,
                        },
                    ],
                }}
            />,
        );

        expect(screen.getByText('12.4 hard min')).toHaveClass('text-ember-ink');
        expect(
            container.querySelectorAll('[class*="bg-ember"][style]'),
        ).toHaveLength(1);
        expect(
            container.querySelectorAll('[class*="bg-leaf"][style]'),
        ).toHaveLength(2);

        openDetails();
        expect(screen.getByText('high HR, easy pace')).toBeInTheDocument();
    });

    it('keeps the pace colouring until the run’s splits carry their costs', () => {
        render(
            <SplitsChart
                rows={rows}
                hardMinutes={{
                    minutes: 0,
                    hr_only_minutes: 0,
                    easy_ceiling_sec_per_km: 330,
                    per_km: null,
                }}
            />,
        );

        expect(screen.getByText('0 hard min')).toHaveClass('text-text-2');
        openDetails();
        expect(screen.queryByText('high HR, easy pace')).toBeNull();
    });
});

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { PastYouComparison, PastYouTrend } from '@/types/inertia';

import PastYouCard from './PastYouCard';

function pair(
    id: number,
    direction: PastYouComparison['direction'] = 'better',
): PastYouComparison {
    const run = {
        activity_id: id,
        date: '2026-06-12',
        km: 8.2,
        pace_sec_per_km: 420,
        average_heartrate: 152,
        elevation_gain_m: 40,
        ingest_state: 'summary',
        effort: null,
    } as const;

    return {
        direction,
        metric: 'pace',
        pace_relation: 'faster',
        days_apart: 90,
        similarity: 0.9,
        pace_delta_sec: 12,
        hr_delta_bpm: -6,
        current: run,
        past: {
            ...run,
            activity_id: id + 100,
            date: '2026-03-14',
            pace_sec_per_km: 432,
        },
    };
}

function trend(overrides: Partial<PastYouTrend> = {}): PastYouTrend {
    return {
        verdict: 'improving',
        window_days: 42,
        comparison_count: 4,
        comparisons: [pair(2), pair(3), pair(4), pair(5, 'flat')],
        mean_pace_delta_sec: 10,
        mean_hr_delta_bpm: -5,
        fitness_delta_ctl: 2.4,
        pace_consistency_now: null,
        pace_consistency_then: null,
        verdict_metric: 'pace',
        pace_relation: 'faster',
        hr_relation: 'lower',
        ...overrides,
    };
}

describe('PastYouCard', () => {
    it('opens with the score alone, the runs behind it closed', () => {
        render(<PastYouCard trend={trend()} />);

        const toggle = screen.getByRole('button', { name: /^3 of 4 better/ });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByText('8.2 km vs mar 14')).not.toBeInTheDocument();
    });

    it('opens to the call, what backs it and every matched run', () => {
        render(<PastYouCard trend={trend()} />);

        fireEvent.click(screen.getByRole('button'));

        expect(
            screen.getByText("you're faster than you were in march."),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'average pace was 10.0 s/km faster, average HR was 5.0 bpm lower.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText('4 matched runs, last 42 days'),
        ).toBeInTheDocument();
        expect(screen.getAllByText('8.2 km vs mar 14')).toHaveLength(4);
    });

    it('says a losing result plainly', () => {
        render(
            <PastYouCard
                trend={trend({
                    verdict: 'slipped',
                    comparisons: [pair(2, 'worse'), pair(3, 'worse')],
                })}
            />,
        );

        expect(screen.getByText('2 of 2 worse')).toBeInTheDocument();
    });

    it('makes no call from too few pairs, but still shows the ones it found', () => {
        render(
            <PastYouCard
                trend={trend({
                    verdict: 'not_enough_history',
                    comparison_count: 1,
                    comparisons: [pair(2)],
                })}
            />,
        );

        expect(
            screen.getByText("one more comparable run and i'll call it."),
        ).toBeInTheDocument();
        fireEvent.click(
            screen.getByRole('button', { name: /^one match so far/ }),
        );
        expect(screen.getByText('8.2 km vs mar 14')).toBeInTheDocument();
        expect(screen.queryByText(/matched runs, last/)).toBeNull();
    });

    it('has nothing to open before the first match', () => {
        render(
            <PastYouCard
                trend={trend({
                    verdict: 'not_enough_history',
                    comparison_count: 0,
                    comparisons: [],
                })}
            />,
        );

        expect(
            screen.getByRole('heading', {
                name: /^nothing to measure this against yet\./,
            }),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
    });
});

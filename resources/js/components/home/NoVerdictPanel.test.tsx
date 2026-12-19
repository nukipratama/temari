import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';

import type { PastYouComparison, PastYouTrend } from '@/types/inertia';

import { labelText } from '@/test/labelText';
import { makeUser, setMockPage } from '@/test/setup';

import NoVerdictPanel from './NoVerdictPanel';

const nearMiss: PastYouComparison = {
    direction: 'better',
    metric: 'pace',
    pace_relation: 'faster',
    days_apart: 90,
    similarity: 0.9,
    pace_delta_sec: 12,
    hr_delta_bpm: -6,
    current: {
        activity_id: 2,
        date: '2026-06-12',
        km: 8.2,
        pace_sec_per_km: 420,
        average_heartrate: 152,
        elevation_gain_m: 40,
        ingest_state: 'summary',
        effort: null,
    },
    past: {
        activity_id: 102,
        date: '2026-03-14',
        km: 8.2,
        pace_sec_per_km: 432,
        average_heartrate: 158,
        elevation_gain_m: 40,
        ingest_state: 'summary',
        effort: null,
    },
};

function trend(comparisons: PastYouComparison[]): PastYouTrend {
    return {
        verdict: 'not_enough_history',
        window_days: 42,
        comparison_count: comparisons.length,
        comparisons,
        mean_pace_delta_sec: null,
        mean_hr_delta_bpm: null,
        fitness_delta_ctl: null,
        pace_consistency_now: null,
        pace_consistency_then: null,
        verdict_metric: 'pace',
        pace_relation: 'faster',
        hr_relation: null,
    };
}

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser() },
        flash: {},
        demoLoginEnabled: false,
    });
});

describe('NoVerdictPanel', () => {
    it('says there is nothing comparable yet, without inventing a verdict', () => {
        render(<NoVerdictPanel trend={trend([])} />);

        expect(
            screen.getByText('nothing to measure this against yet.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                "run something twice and i'll tell you exactly what changed.",
            ),
        ).toBeInTheDocument();
    });

    it('reads one pair differently from none', () => {
        render(<NoVerdictPanel trend={trend([nearMiss])} />);

        expect(
            screen.getByText('one match so far. not a trend yet.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText("one more comparable run and i'll call it."),
        ).toBeInTheDocument();
    });

    it('shows two pairs as an early read without drawing a verdict', () => {
        render(
            <NoVerdictPanel
                trend={trend([
                    nearMiss,
                    {
                        ...nearMiss,
                        current: { ...nearMiss.current, activity_id: 3 },
                    },
                ])}
            />,
        );

        expect(
            screen.getByText('two comparable runs so far. not a trend yet.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                "one more comparable run and i'll call the trend.",
            ),
        ).toBeInTheDocument();
    });

    it('shows the single pair it did find, so the near miss is visible', () => {
        render(<NoVerdictPanel trend={trend([nearMiss])} />);

        expect(screen.getByText('8.2 km vs mar 14')).toBeInTheDocument();
        expect(screen.getByRole('link')).toHaveAttribute(
            'href',
            '/activities/2',
        );
    });

    it('shows no evidence list at all when nothing matched', () => {
        render(<NoVerdictPanel trend={trend([])} />);

        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('still labels the window it looked at', () => {
        render(<NoVerdictPanel trend={trend([])} />);

        expect(
            screen.getByText(labelText('You vs past you · last 42 days')),
        ).toBeInTheDocument();
    });
});

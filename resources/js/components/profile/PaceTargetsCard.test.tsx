import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PaceTargetsCard, { type WeekSession } from './PaceTargetsCard';

const PACES = { easy: 370, marathon: 320, threshold: 292, interval: 268 };

const WEEK: WeekSession[] = [
    { weekday: 'mon', session_type: 'easy', distance_km: 6.4, is_today: false },
    { weekday: 'wed', session_type: 'tempo', distance_km: 9.8, is_today: true },
    { weekday: 'sat', session_type: 'easy', distance_km: 7.2, is_today: false },
    {
        weekday: 'sun',
        session_type: 'long',
        distance_km: 16.4,
        is_today: false,
    },
];

/** The server flags the day it is on; a week with none is a day off the plan. */
const WEEK_OFF_PLAN: WeekSession[] = WEEK.map((session) => ({
    ...session,
    is_today: false,
}));

describe('PaceTargetsCard', () => {
    it('lists the four targets slowest first, with their formatted pace', () => {
        render(<PaceTargetsCard paces={PACES} />);

        const rungs = screen.getAllByRole('listitem');

        expect(rungs).toHaveLength(4);
        expect(rungs[0]).toHaveTextContent('easy');
        expect(rungs[0]).toHaveTextContent('6:10');
        expect(rungs[1]).toHaveTextContent('long run');
        expect(rungs[1]).not.toHaveTextContent('marathon');
        expect(rungs[2]).toHaveTextContent('tempo');
        expect(rungs[3]).toHaveTextContent('interval');
        expect(rungs[3]).toHaveTextContent('4:28');
    });

    it('describes each pace in words when the week holds no plan', () => {
        render(<PaceTargetsCard paces={PACES} />);

        expect(screen.getByText('most of your runs')).toBeInTheDocument();
        expect(screen.getByText('long steady efforts')).toBeInTheDocument();
        expect(
            screen.getByText('comfortably hard, 20–40 min'),
        ).toBeInTheDocument();
        expect(screen.getByText('short hard reps')).toBeInTheDocument();
    });

    it('names the days this week asks for each pace, with the distance of a single one', () => {
        render(<PaceTargetsCard paces={PACES} weekSessions={WEEK} />);

        expect(screen.getByText('mon, sat')).toBeInTheDocument();
        expect(screen.getByText('sun · 16k')).toBeInTheDocument();
        expect(screen.getByText('wed · 10k')).toBeInTheDocument();
        expect(screen.getByText('none this week')).toBeInTheDocument();
    });

    it('leaves the distance off a day too short to round to a kilometre', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                weekSessions={[
                    {
                        weekday: 'tue',
                        session_type: 'interval',
                        distance_km: 0,
                        is_today: false,
                    },
                ]}
            />,
        );

        expect(screen.getByText('tue')).toBeInTheDocument();
    });

    it('marks the pace today is run at, and only that one', () => {
        render(<PaceTargetsCard paces={PACES} weekSessions={WEEK} />);

        expect(screen.getAllByText('today')).toHaveLength(1);
        expect(screen.getAllByRole('listitem')[2]).toHaveTextContent('today');
    });

    it('marks nothing when today is off the plan', () => {
        render(<PaceTargetsCard paces={PACES} weekSessions={WEEK_OFF_PLAN} />);

        expect(screen.queryByText('today')).not.toBeInTheDocument();
    });

    it('marks nothing when today prescribes a session no pace answers to', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                weekSessions={[
                    {
                        weekday: 'wed',
                        session_type: 'race',
                        distance_km: 21.1,
                        is_today: true,
                    },
                ]}
            />,
        );

        expect(screen.queryByText('today')).not.toBeInTheDocument();
    });

    it('names the record the paces came from, and when it was set', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                source={{
                    category: 'half_marathon',
                    set_at: '2026-05-19',
                    stale: false,
                    confidence: 'provisional',
                    evidence_id: null,
                    evidence_kind: null,
                    distance_m: null,
                    corroborating_quality_count: 0,
                    quality_category: null,
                    quality_set_at: null,
                    quality_evidence_kind: null,
                    quality_distance_m: null,
                }}
            />,
        );

        expect(
            screen.getByText(
                'per km, from your half marathon record on may 19',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText('old result')).not.toBeInTheDocument();
    });

    it('says the record is old when none is recent enough to stand behind the paces', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                source={{
                    category: '5km',
                    set_at: '2024-01-08',
                    stale: true,
                    confidence: 'stale',
                    evidence_id: null,
                    evidence_kind: null,
                    distance_m: null,
                    corroborating_quality_count: 0,
                    quality_category: null,
                    quality_set_at: null,
                    quality_evidence_kind: null,
                    quality_distance_m: null,
                }}
            />,
        );

        expect(
            screen.getByText('per km, from your 5 km record on jan 8'),
        ).toBeInTheDocument();
        expect(screen.getByText('old result')).toBeInTheDocument();
    });

    it('names both records when tempo and interval read a fresher one', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                source={{
                    category: 'half_marathon',
                    set_at: '2026-05-17',
                    stale: false,
                    confidence: 'provisional',
                    evidence_id: null,
                    evidence_kind: null,
                    distance_m: null,
                    corroborating_quality_count: 0,
                    quality_category: '5km',
                    quality_set_at: '2026-08-29',
                    quality_evidence_kind: null,
                    quality_distance_m: null,
                }}
            />,
        );

        expect(
            screen.getByText(
                'tempo and interval from your 5 km record on aug 29',
            ),
        ).toBeInTheDocument();
    });

    it('names a confirmed effort behind tempo and interval by its distance', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                source={{
                    category: 'half_marathon',
                    set_at: '2026-05-17',
                    stale: false,
                    confidence: 'confirmed',
                    evidence_id: null,
                    evidence_kind: null,
                    distance_m: null,
                    corroborating_quality_count: 0,
                    quality_category: 'confirmed_time_trial',
                    quality_set_at: '2026-08-29',
                    quality_evidence_kind: 'time_trial',
                    quality_distance_m: 5_000,
                }}
            />,
        );

        expect(
            screen.getByText('tempo and interval from your 5K on aug 29'),
        ).toBeInTheDocument();
    });

    it('falls back to the raw category when the record has no label', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                source={{
                    category: 'best_90min',
                    set_at: '2026-05-17',
                    stale: false,
                    confidence: 'provisional',
                    evidence_id: null,
                    evidence_kind: null,
                    distance_m: null,
                    corroborating_quality_count: 0,
                    quality_category: null,
                    quality_set_at: null,
                    quality_evidence_kind: null,
                    quality_distance_m: null,
                }}
            />,
        );

        expect(
            screen.getByText('per km, from your best_90min record on may 17'),
        ).toBeInTheDocument();
    });

    it('names an effort that is not a record by its distance', () => {
        render(
            <PaceTargetsCard
                paces={PACES}
                source={{
                    category: 'training_run',
                    set_at: '2026-09-20',
                    stale: false,
                    confidence: 'provisional',
                    evidence_id: null,
                    evidence_kind: null,
                    distance_m: 10_000,
                    corroborating_quality_count: 0,
                    quality_category: null,
                    quality_set_at: null,
                    quality_evidence_kind: null,
                    quality_distance_m: null,
                }}
            />,
        );

        expect(
            screen.getByText('per km, from your 10K on sep 20'),
        ).toBeInTheDocument();
    });

    it('says only what the numbers are when nothing is known about the source', () => {
        render(<PaceTargetsCard paces={PACES} />);

        expect(screen.getByText('per km')).toBeInTheDocument();
    });
});

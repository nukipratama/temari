import type { ComponentProps } from 'react';

import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { FitnessChartAnnotations } from '@/components/trends/panels/FitnessPanel';
import type { AnalysisPayload, TrainingLoad } from '@/types/inertia';

import { setMockDeferred, setMockPage } from '@/test/setup';

import Trends from './Trends';

function narrationPayload(content: string): AnalysisPayload {
    return {
        id: 1,
        status: 'done',
        content,
        title: null,
        type: 'trend_read',
        is_zone_dependent: true,
        subject_type: 'trend_read_user_range',
        subject_id: 1,
        discriminator: 'arc',
    };
}

const NARRATION = narrationPayload(
    'holding steady this week.\n\nno real swing either way.',
);

const LOAD: TrainingLoad = {
    form: -2.5,
    form_status: 'optimal',
    form_known_from: '2026-01-01',
    ctl_42d: 42,
    atl_7d: 44.5,
    weekly_trimp: 320,
    weekly_trimp_range: { low: 280, high: 360 },
    monotony: 1.2,
    monotony_range: { low: 1.0, high: 1.6 },
    strain: 384,
    strain_range: { low: 300, high: 460 },
};

const NO_ANNOTATIONS: FitnessChartAnnotations = { deload: [] };

const BASE_PROPS: ComponentProps<typeof Trends> = {
    load: LOAD,
    ctlTrend: [],
    weekComparison: {
        this_week_km: 18.4,
        last_week_km: 22.1,
        this_week_runs: 3,
        last_week_runs: 4,
        date_ranges: {
            this_week: { end: '2026-05-14' },
            load: { start: '2026-05-08', end: '2026-05-14' },
        },
    },
    narration: NARRATION,
    chartAnnotations: NO_ANNOTATIONS,
    records: [{ category: '5km', value_sec: 1716, set_at: '2026-04-20' }],
};

const RACE = {
    id: 1,
    race_date: '2099-11-08',
    distance_m: 10_000,
    goal_time_sec: 3120,
    name: 'Bandung 10K',
};

const HISTORY = {
    target_time_sec: 3120,
    points: ['2026-08-03', '2026-10-04'].map((date, i) => ({
        date,
        supported_time_sec: 3300 - i * 195,
        source: { distance_m: 5000, date: '2026-07-20' },
        new_source: false,
    })),
};

/** A year of daily points so the fitness chart has data to draw. */
function yearOfTrend() {
    return Array.from({ length: 365 }, (_, i) => ({
        date: `2026-01-${String((i % 28) + 1).padStart(2, '0')}`,
        ctl: 40 + i * 0.05,
        atl: 30,
        form_status: 'optimal' as const,
    }));
}

describe('Trends', () => {
    it('shows the AI pause banner while generation is paused', () => {
        setMockPage({ aiPaused: true });

        render(<Trends {...BASE_PROPS} />);

        expect(screen.getByText(/catching our breath/)).toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        render(<Trends {...BASE_PROPS} />);

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('orders the page: fitness hero, week, load, records, race', () => {
        setMockPage({ activeRace: RACE });
        const { container } = render(
            <Trends
                {...BASE_PROPS}
                ctlTrend={yearOfTrend()}
                supportedHistory={HISTORY}
            />,
        );

        const text = container.textContent;
        const order = [
            '10K your runs support',
            '51:45',
            'holding steady this week.',
            'this week so far',
            'training load 58: steady',
            'records',
            'Bandung 10K in',
        ].map((part) => text.indexOf(part));

        expect(order).not.toContain(-1);
        expect(order).toEqual([...order].sort((a, b) => a - b));
        expect(text).not.toContain('long-term load');
    });

    it('leads with long-term load while the race has no season to show, each figure once', () => {
        setMockPage({ activeRace: RACE });
        const { container } = render(
            <Trends {...BASE_PROPS} ctlTrend={yearOfTrend()} />,
        );

        const text = container.textContent;
        expect(text.match(/long-term load/g)).toHaveLength(1);
        expect(screen.getAllByText('58')).toHaveLength(1);
        expect(text.match(/load balance/g)).toHaveLength(1);
        expect(text.match(/steady(?! this week)/g)).toHaveLength(1);
        expect(text).not.toContain('52:00');
        expect(text).not.toContain('your target');
    });

    it('opens a record and the race in one tap', () => {
        setMockPage({ activeRace: RACE });
        render(<Trends {...BASE_PROPS} />);

        expect(screen.getByRole('link', { name: /28:36/ })).toHaveAttribute(
            'href',
            '/records/5km',
        );
        expect(
            screen.getByRole('link', { name: 'all 11 records' }),
        ).toHaveAttribute('href', '/records');
        expect(
            screen.getByRole('link', { name: /Bandung 10K in/ }),
        ).toHaveAttribute('href', '/race');
    });

    it('leads with long-term load without a race', () => {
        render(
            <Trends
                {...BASE_PROPS}
                ctlTrend={yearOfTrend()}
                supportedHistory={HISTORY}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'set a race' }),
        ).toBeInTheDocument();
        expect(screen.getByText('58')).toHaveClass('type-hero');
        expect(screen.getByText('load balance: steady')).toBeInTheDocument();
        expect(screen.queryByText(/your runs support/)).not.toBeInTheDocument();
    });

    it('holds every block back behind a skeleton until its props land', () => {
        setMockDeferred([
            'narration',
            'weekComparison',
            'load',
            'ctlTrend',
            'chartAnnotations',
            'records',
            'supportedHistory',
        ]);

        const { container } = render(<Trends />);

        expect(screen.queryByText('this week so far')).not.toBeInTheDocument();
        expect(screen.queryByText('records')).not.toBeInTheDocument();
        expect(container.querySelectorAll('.skeleton')).toHaveLength(3);
        expect(screen.getByRole('status')).toBeInTheDocument();
    });
});

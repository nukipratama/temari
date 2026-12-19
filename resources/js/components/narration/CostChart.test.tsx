import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type {
    AthleteRow,
    CostChart as CostChartData,
} from '@/pages/Narration/types';

import CostChart from './CostChart';

const CHART: CostChartData = {
    kinds: [
        { kind: 'briefing', label: 'Briefing', cost: 0.4 },
        { kind: 'weekly_recap', label: 'WeeklyRecap', cost: 0.1 },
    ],
    days: [
        {
            day: '2026-09-09',
            cost: 0.3,
            tokens: 3000,
            byKind: { briefing: 0.2, weekly_recap: 0.1 },
        },
        {
            day: '2026-09-10',
            cost: 0.2,
            tokens: 2000,
            byKind: { briefing: 0.2 },
        },
    ],
};

const ATHLETE: AthleteRow = {
    user_id: 7,
    user_name: 'Nuki',
    is_demo: false,
    deleted: false,
    last_seen_at: null,
    away: false,
    today: 0.2,
    last7: 0.5,
    last30: 0.5,
    calls: 4,
    tokens: 5000,
    ceiling: 1,
    ceiling_overridden: false,
    capped: false,
    sparkline: [{ day: '2026-09-10', cost: 0.2 }],
    served: {
        llm: 3,
        rule_based: 1,
        unknown: 0,
        reasons: {
            demo: 0,
            capped: 0,
            return: 0,
            history: 0,
            short_run: 0,
            content_filter: 0,
            rejected_output: 0,
            unattributed: 1,
        },
    },
    flags: 0,
    dead_lettered: 0,
};

function renderChart(overrides: Partial<Parameters<typeof CostChart>[0]> = {}) {
    return render(
        <CostChart
            chart={CHART}
            currency="USD"
            athletes={[ATHLETE]}
            selected={null}
            onSelect={vi.fn()}
            {...overrides}
        />,
    );
}

describe('CostChart', () => {
    it('totals the range in the header', () => {
        renderChart();

        expect(screen.getByText('$0.50')).toBeInTheDocument();
    });

    it('draws a dashed median line labelled with the median day cost', () => {
        renderChart();

        expect(screen.getByText(/median day \$0\.25/)).toBeInTheDocument();
    });

    it('labels each day bar with its own cost', () => {
        renderChart();

        expect(screen.getByLabelText('sep 9: $0.30')).toBeInTheDocument();
    });

    it('offers every athlete plus an all-athletes option', () => {
        renderChart();

        expect(
            screen.getByRole('option', { name: 'All athletes' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('option', { name: 'Nuki' }),
        ).toBeInTheDocument();
    });

    it('reports the chosen athlete as a number', () => {
        const onSelect = vi.fn();
        renderChart({ onSelect });

        fireEvent.change(screen.getByLabelText('athlete'), {
            target: { value: '7' },
        });

        expect(onSelect).toHaveBeenCalledWith(7);
    });

    it('reports clearing the filter as null rather than an empty string', () => {
        const onSelect = vi.fn();
        renderChart({ onSelect, selected: 7 });

        fireEvent.change(screen.getByLabelText('athlete'), {
            target: { value: '' },
        });

        expect(onSelect).toHaveBeenCalledWith(null);
    });

    it('lets a day label shrink below its text rather than push past the card', () => {
        renderChart();

        const label = screen.getByTitle('sep 9');

        expect(label.parentElement?.className).toContain('min-w-0');
    });

    it('keeps the athlete select inside the card whatever the names are', () => {
        renderChart();

        const select = screen.getByLabelText('athlete');

        expect(select.className).toContain('w-full');
        expect(select.parentElement?.className).toContain('max-w-full');
    });

    it('falls back to an empty state when nothing billed in the range', () => {
        renderChart({ chart: { kinds: [], days: [] } });

        expect(
            screen.getByText('No token usage recorded in this range yet.'),
        ).toBeInTheDocument();
    });
});

import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { Budget, CostChart } from '@/pages/Narration/types';

import { formatTimestamp } from '@/pages/Narration/helpers';

import TodayPanel from './TodayPanel';

const BUDGET: Budget = {
    todayCost: 1.87,
    tokens: { prompt: 8000, completion: 2000, cached: 6000, total: 10000 },
    dailyCeiling: 2,
    perUserCeiling: 1,
    gatewayPausedAt: null,
    athletes: 2,
    currency: 'USD',
    trippedAt: null,
    degradedFills: 0,
    degradedBreakdown: [],
};

const CHART: CostChart = {
    kinds: [],
    days: [
        { day: '2026-09-14', cost: 0.3, tokens: 1000, byKind: {} },
        { day: '2026-09-15', cost: 1.5, tokens: 8000, byKind: {} },
        { day: '2026-09-16', cost: 0.6, tokens: 2000, byKind: {} },
        { day: '2026-09-17', cost: 1.87, tokens: 10000, byKind: {} },
    ],
};

describe('TodayPanel', () => {
    it("reads today's spend with no app-wide meter, since tokengate holds the budget", () => {
        render(<TodayPanel budget={BUDGET} chart={CHART} />);

        expect(screen.getByText('$1.87')).toBeInTheDocument();
        expect(screen.queryByRole('progressbar')).not.toBeInTheDocument();
        expect(screen.queryByText(/ceiling/)).not.toBeInTheDocument();
        expect(screen.queryByText(/paused/)).not.toBeInTheDocument();
    });

    it('says narration is paused on a spent tokengate budget, and since when', () => {
        render(
            <TodayPanel
                budget={{
                    ...BUDGET,
                    gatewayPausedAt: '2026-09-17T14:22:00+07:00',
                }}
                chart={CHART}
            />,
        );

        expect(
            screen.getByText('paused: tokengate budget spent'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                `since ${formatTimestamp('2026-09-17T14:22:00+07:00')}`,
            ),
        ).toBeInTheDocument();
    });

    it("shows today's token total and its cached slice beside the spend", () => {
        render(<TodayPanel budget={BUDGET} chart={CHART} />);

        expect(
            screen.getByText('10,000 tokens · 6,000 cached'),
        ).toBeInTheDocument();
    });

    it('labels the median, yesterday and the busiest prior day', () => {
        render(<TodayPanel budget={BUDGET} chart={CHART} />);

        expect(screen.getByText('median day, 30d')).toBeInTheDocument();
        expect(screen.getByText('$1.05')).toBeInTheDocument();
        expect(screen.getByText('5,000 tok')).toBeInTheDocument();

        expect(screen.getByText('yesterday')).toBeInTheDocument();
        expect(screen.getByText('$0.60')).toBeInTheDocument();
        expect(screen.getByText('2,000 tok')).toBeInTheDocument();

        expect(
            screen.getByText('busiest day before today'),
        ).toBeInTheDocument();
        expect(screen.getByText('$1.50')).toBeInTheDocument();
        expect(screen.getByText('8,000 tok')).toBeInTheDocument();
    });

    it('excludes today itself from the busiest-prior-day reference', () => {
        render(<TodayPanel budget={BUDGET} chart={CHART} />);

        // The busiest of the three days before today is $1.50, not today's $1.87.
        const busiest = screen.getByText(
            'busiest day before today',
        ).nextElementSibling;
        expect(busiest).toHaveTextContent('$1.50');
    });

    it('shows dashes for every reference when there is no chart history yet', () => {
        render(
            <TodayPanel
                budget={{ ...BUDGET, todayCost: 0 }}
                chart={{ kinds: [], days: [] }}
            />,
        );

        expect(screen.getByText('no days yet')).toBeInTheDocument();
        expect(screen.getAllByText('—').length).toBeGreaterThanOrEqual(2);
    });
});

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type {
    AthleteRow,
    Budget,
    ContentFilterSummary,
} from '@/pages/Narration/types';

import { formatTimestamp } from '@/pages/Narration/helpers';
import { defined } from '@/test/defined';
import { formMock } from '@/test/setup';

import FaultStrip from './FaultStrip';

const BUDGET: Budget = {
    todayCost: 1,
    tokens: { prompt: 3000, completion: 1000, cached: 500, total: 4000 },
    dailyCeiling: 3,
    perUserCeiling: 1,
    gatewayPausedAt: null,
    athletes: 3,
    currency: 'USD',
    trippedAt: null,
    degradedFills: 0,
    degradedBreakdown: [],
};

const CONTENT_FILTER: ContentFilterSummary = { trips: 0, pct: null };

const ATHLETE: AthleteRow = {
    user_id: 7,
    user_name: 'Nuki',
    is_demo: false,
    deleted: false,
    last_seen_at: null,
    away: false,
    today: 1,
    last7: 4,
    last30: 10,
    calls: 42,
    tokens: 84000,
    ceiling: 1,
    ceiling_overridden: false,
    capped: false,
    sparkline: [],
    served: {
        llm: 0,
        rule_based: 0,
        unknown: 0,
        reasons: {
            demo: 0,
            capped: 0,
            return: 0,
            history: 0,
            short_run: 0,
            content_filter: 0,
            rejected_output: 0,
            unattributed: 0,
        },
    },
    flags: 0,
    dead_lettered: 0,
};

function renderStrip(
    overrides: Partial<Parameters<typeof FaultStrip>[0]> = {},
) {
    return render(
        <FaultStrip
            pauseReason={null}
            budget={BUDGET}
            cappedToday={0}
            athletes={[ATHLETE]}
            contentFilter={CONTENT_FILTER}
            {...overrides}
        />,
    );
}

describe('FaultStrip', () => {
    it('collapses to a single quiet line when nothing is wrong', () => {
        renderStrip();

        expect(screen.getByText(/nothing on fire/)).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('surfaces a pause with the recover-all action', () => {
        renderStrip({ pauseReason: 'kill_switch' });

        expect(screen.getByText('generation paused')).toBeInTheDocument();
        expect(screen.getByText('kill switch off')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'recover all' }),
        ).toBeInTheDocument();
    });

    it('leaves a spent tokengate budget to its own tile instead of a pause tile', () => {
        renderStrip({
            pauseReason: 'cost_ceiling',
            budget: { ...BUDGET, gatewayPausedAt: '2026-09-17T14:22:00+07:00' },
        });

        expect(screen.queryByText('generation paused')).not.toBeInTheDocument();
        expect(screen.getAllByText('tokengate budget spent')).toHaveLength(1);
        expect(screen.getByText('1 thing needs you')).toBeInTheDocument();
    });

    it('shows an unmapped pause reason as-is rather than hiding it', () => {
        renderStrip({ pauseReason: 'something_new' });

        expect(screen.getByText('something_new')).toBeInTheDocument();
    });

    it('names when the tokengate budget ran out and how much degraded today', () => {
        renderStrip({
            budget: {
                ...BUDGET,
                gatewayPausedAt: '2026-09-17T14:22:00+07:00',
                trippedAt: '2026-09-17T14:22:00+07:00',
                degradedFills: 41,
                degradedBreakdown: [],
            },
        });

        expect(screen.getByText('tokengate budget spent')).toBeInTheDocument();
        expect(
            screen.getByText(
                `since ${formatTimestamp('2026-09-17T14:22:00+07:00')}`,
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText('41 answers served rule-based today.'),
        ).toBeInTheDocument();
    });

    it('raises no budget fault for a per-athlete ceiling trip alone', () => {
        renderStrip({
            budget: {
                ...BUDGET,
                trippedAt: '2026-09-17T14:22:00+07:00',
                degradedFills: 3,
                degradedBreakdown: [],
            },
        });

        expect(
            screen.queryByText('tokengate budget spent'),
        ).not.toBeInTheDocument();
    });

    it('names every athlete capped today', () => {
        renderStrip({
            cappedToday: 1,
            athletes: [{ ...ATHLETE, capped: true }],
        });

        expect(screen.getByText('1 athlete capped today')).toBeInTheDocument();
        expect(screen.getByText('Nuki')).toBeInTheDocument();
    });

    it('posts a per-athlete retry for every athlete with a dead-lettered block', () => {
        renderStrip({
            athletes: [
                { ...ATHLETE, dead_lettered: 2 },
                { ...ATHLETE, user_id: 8, user_name: 'Rani', dead_lettered: 1 },
            ],
        });

        expect(screen.getByText('3 dead-lettered blocks')).toBeInTheDocument();
        expect(screen.getByText('Nuki 2 · Rani 1')).toBeInTheDocument();

        const buttons = screen.getAllByRole('button', { name: 'retry failed' });
        expect(buttons).toHaveLength(2);

        fireEvent.click(defined(buttons[0]));
        expect(formMock.post).toHaveBeenCalledWith(
            '/devtools/narration/athletes/7/retry-failed',
            expect.anything(),
        );
    });

    it('names the content-filter trip rate', () => {
        renderStrip({ contentFilter: { trips: 7, pct: 0.4 } });

        expect(screen.getByText('7 content-filter trips')).toBeInTheDocument();
        expect(screen.getByText('0.4% of calls in range')).toBeInTheDocument();
    });

    it('stacks every open fault at once', () => {
        renderStrip({
            pauseReason: 'config',
            budget: {
                ...BUDGET,
                gatewayPausedAt: '2026-09-17T14:22:00+07:00',
                trippedAt: '2026-09-17T14:22:00+07:00',
                degradedFills: 41,
                degradedBreakdown: [],
            },
            cappedToday: 1,
            athletes: [{ ...ATHLETE, capped: true, dead_lettered: 1 }],
            contentFilter: { trips: 3, pct: 1 },
        });

        expect(screen.getByText('5 things need you')).toBeInTheDocument();
    });
});

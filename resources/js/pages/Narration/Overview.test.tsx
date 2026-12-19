import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { defined } from '@/test/defined';
import { setMockPage } from '@/test/setup';

import type { NarrationOverviewProps } from './types';

import Overview from './Overview';

const baseProps: NarrationOverviewProps = {
    range: 'custom',
    from: '2026-05-01',
    to: '2026-05-19',
    kind: null,
    origin: null,
    athlete: null,
    totals: {
        prompt: 1000,
        completion: 400,
        total: 1400,
        cached: 200,
        calls: 6,
        cost: 0.42,
        truncated_calls: 0,
    },
    byKind: [
        {
            kind: 'run-insight',
            prompt: 700,
            completion: 300,
            total: 1000,
            cached: 150,
            calls: 4,
            cost: 0.3,
            truncated_calls: 0,
            avg_latency_ms: 1200,
            max_latency_ms: 2400,
            avg_steps: 2,
            cached_pct: 40,
            reasoning_pct: 10,
        },
    ],
    byDeployment: [
        {
            deployment: 'nuki-mini',
            prompt: 1000,
            completion: 400,
            total: 1400,
            calls: 6,
            cost: 0.42,
        },
    ],
    byOrigin: [
        {
            origin: 'ingest',
            label: 'Ingest cascade',
            prompt: 1000,
            completion: 400,
            total: 1400,
            calls: 6,
            cost: 0.42,
        },
    ],
    availableKinds: [{ value: 'run-insight', label: 'RunInsight' }],
    availableOrigins: [{ value: 'ingest', label: 'Ingest cascade' }],
    budget: {
        todayCost: 0.42,
        tokens: { prompt: 1000, completion: 400, cached: 200, total: 1400 },
        dailyCeiling: 3,
        perUserCeiling: 1,
        gatewayPausedAt: null,
        athletes: 3,
        currency: 'USD',
        trippedAt: null,
        degradedFills: 0,
        degradedBreakdown: [],
    },
    contentFilter: { trips: 0, pct: 0 },
    chart: {
        kinds: [{ kind: 'run-insight', label: 'RunInsight', cost: 0.42 }],
        days: [
            {
                day: '2026-05-18',
                cost: 0.42,
                tokens: 1400,
                byKind: { 'run-insight': 0.42 },
            },
        ],
    },
    athletes: [
        {
            user_id: 7,
            user_name: 'Alice',
            is_demo: false,
            deleted: false,
            last_seen_at: null,
            away: false,
            today: 0.42,
            last7: 0.42,
            last30: 0.42,
            calls: 6,
            tokens: 1400,
            ceiling: 1,
            ceiling_overridden: false,
            capped: false,
            sparkline: [{ day: '2026-05-18', cost: 0.42 }],
            served: {
                llm: 5,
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
        },
    ],
    cappedToday: 0,
    pauseReason: null,
};

describe('Narration overview page', () => {
    it('is the page module app.tsx resolves for the name "Narration/Overview"', async () => {
        const pages = import.meta.glob('./**/*.tsx');
        const importer = defined(pages['./Overview.tsx']);

        expect(importer).toBeTypeOf('function');
        const module = (await importer()) as { default: unknown };
        expect(module.default).toBe(Overview);
    });

    it('renders the devtools header', () => {
        render(<Overview {...baseProps} />);

        expect(screen.getByText('narration')).toBeInTheDocument();
        expect(
            screen.getByText('What the narration pipeline costs, per athlete.'),
        ).toBeInTheDocument();
    });

    it('opens on the overview tab: today panel, cost chart and who drove it', () => {
        render(<Overview {...baseProps} />);

        expect(screen.getByText('today, app-wide')).toBeInTheDocument();
        expect(screen.getByText('daily cost')).toBeInTheDocument();
        expect(screen.getByText('who drove it')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Alice' })).toBeInTheDocument();
    });

    it('collapses the fault region to a quiet line when nothing is wrong', () => {
        render(<Overview {...baseProps} />);

        expect(screen.getByText(/nothing on fire/)).toBeInTheDocument();
    });

    it('keeps the kind, deployment and origin tables off the overview tab', () => {
        render(<Overview {...baseProps} />);

        expect(screen.queryByText('by kind')).not.toBeInTheDocument();
        expect(screen.queryByText('by deployment')).not.toBeInTheDocument();
        expect(screen.queryByText('by origin')).not.toBeInTheDocument();
    });

    it('swaps to the breakdown tables on the breakdown tab', () => {
        render(<Overview {...baseProps} />);

        fireEvent.click(screen.getByRole('button', { name: 'breakdown' }));

        expect(screen.getByText('by kind')).toBeInTheDocument();
        expect(screen.getByText('by deployment')).toBeInTheDocument();
        expect(screen.getByText('by origin')).toBeInTheDocument();
        expect(screen.queryByText('daily cost')).not.toBeInTheDocument();
    });

    it('keeps the range filters visible on both tabs', () => {
        render(<Overview {...baseProps} />);

        fireEvent.click(screen.getByRole('button', { name: 'breakdown' }));

        expect(screen.getByText('2026-05-01')).toBeInTheDocument();
    });

    it('renders the flash info banner when present', () => {
        setMockPage({ flash: { info: 'Retrying 2 blocks for Charlie.' } });
        render(<Overview {...baseProps} />);

        expect(
            screen.getByText('Retrying 2 blocks for Charlie.'),
        ).toBeInTheDocument();
    });

    it('renders no flash banner when there is nothing to confirm', () => {
        render(<Overview {...baseProps} />);

        expect(screen.queryByLabelText('Close')).not.toBeInTheDocument();
    });

    it('gives the operator tables the page width its own header already uses', () => {
        const { container } = render(<Overview {...baseProps} />);

        const column = container.querySelector('.reveal');

        expect(column?.className).toContain('min-[1280px]:max-w-page');
        expect(column?.className).not.toContain('max-w-column-wide');
    });

    it('has exactly one main landmark and one h1 on both tabs', () => {
        render(<Overview {...baseProps} />);

        expect(screen.getAllByRole('main')).toHaveLength(1);
        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);

        fireEvent.click(screen.getByRole('button', { name: 'breakdown' }));

        expect(screen.getAllByRole('main')).toHaveLength(1);
        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('passes the budget currency down to every money figure', () => {
        render(
            <Overview
                {...baseProps}
                budget={{ ...baseProps.budget, currency: 'IDR' }}
            />,
        );

        expect(screen.getAllByText(/^Rp /).length).toBeGreaterThan(1);
    });
});

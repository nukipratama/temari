import { act, fireEvent, render, screen } from '@testing-library/react';
import { createElement, useImperativeHandle, type Ref } from 'react';
import { describe, expect, it, vi } from 'vitest';

import { defined } from '@/test/defined';

import FitnessPanel, {
    type FitnessChartAnnotations,
    type FitnessTrendPoint,
} from './FitnessPanel';

type ChartData = {
    labels: string[];
    datasets: Array<{
        label: string;
        data: number[];
        pointRadius: number[];
    }>;
};

type OverlayLike = {
    deloadIndices: number[];
    cursorIndex: number | null;
};
type ChartOptionsLike = {
    scales?: { x?: { display?: boolean; ticks?: { maxTicksLimit?: number } } };
    plugins?: {
        tooltip?: { enabled?: boolean };
        fitnessOverlay?: OverlayLike;
    };
    onHover?: (
        event: unknown,
        elements: Array<{ index: number }>,
        chart: unknown,
    ) => void;
};

let lastData: ChartData | null = null;
let lastOptions: ChartOptionsLike | null = null;

vi.mock('react-chartjs-2', () => ({
    Line: (props: {
        data: ChartData;
        options?: ChartOptionsLike;
        ref?: Ref<unknown>;
    }) => {
        lastData = props.data;
        lastOptions = props.options ?? null;
        useImperativeHandle(props.ref, () => ({ update: () => {} }));
        return createElement('div', { 'data-testid': 'line-chart' });
    },
}));

function pointsOverDays(days: number): FitnessTrendPoint[] {
    return Array.from({ length: days }, (_, i) => {
        const ctl = 40 + i * 0.1;
        return {
            date: `2026-01-${String((i % 28) + 1).padStart(2, '0')}`,
            ctl,
            atl: ctl - 25,
            form_status: 'fresh' as const,
        };
    });
}

describe('FitnessPanel', () => {
    it('shows the not-enough-history empty state when the trend is empty', () => {
        render(<FitnessPanel trend={[]} />);

        expect(
            screen.getByText(/not enough training history yet/),
        ).toBeInTheDocument();
        expect(screen.queryByTestId('line-chart')).not.toBeInTheDocument();
    });

    it('draws the trailing 3M (90 days) by default out of a longer history', async () => {
        render(<FitnessPanel trend={pointsOverDays(365)} />);

        expect(await screen.findByTestId('line-chart')).toBeInTheDocument();
        expect(lastData!.datasets).toHaveLength(1);
        expect(defined(lastData!.datasets[0]).label).toBe('long-term load');
        expect(defined(lastData!.datasets[0]).data).toHaveLength(90);
    });

    it('re-slices the chart when a range chip is picked', async () => {
        render(<FitnessPanel trend={pointsOverDays(365)} />);
        await screen.findByTestId('line-chart');

        fireEvent.click(screen.getByRole('button', { name: '1M' }));
        expect(defined(lastData!.datasets[0]).data).toHaveLength(30);

        fireEvent.click(screen.getByRole('button', { name: '1Y' }));
        expect(defined(lastData!.datasets[0]).data).toHaveLength(365);
    });

    it('disables the default tooltip box in favour of the scrub readout', async () => {
        render(<FitnessPanel trend={pointsOverDays(30)} />);

        expect(await screen.findByTestId('line-chart')).toBeInTheDocument();
        expect(lastOptions!.plugins!.tooltip!.enabled).toBe(false);
    });

    it('leads with the value now, then the change since the range start and the best this year', async () => {
        render(<FitnessPanel trend={pointsOverDays(90)} />);

        expect(await screen.findByTestId('line-chart')).toBeInTheDocument();
        expect(screen.getByText('49')).toHaveClass('type-hero');
        expect(
            screen.getAllByRole('listitem').map((fact) => fact.textContent),
        ).toEqual(['+9 since jan', 'best this year']);
    });

    it('opens the long-term load explainer outside any paragraph, where a block is valid', () => {
        render(<FitnessPanel trend={pointsOverDays(10)} />);

        fireEvent.click(
            screen.getByRole('button', { name: /^Explain long-term load/i }),
        );

        expect(screen.getByRole('dialog').closest('p')).toBeNull();
    });

    it('names the best this year when today is below it, and a level or falling load', async () => {
        const trend = pointsOverDays(90);
        trend[40] = { ...defined(trend[40]), ctl: 90 };
        trend[89] = { ...defined(trend[89]), ctl: 35 };
        const { rerender } = render(<FitnessPanel trend={trend} />);

        expect(await screen.findByTestId('line-chart')).toBeInTheDocument();
        expect(screen.getByText('−5 since jan')).toBeInTheDocument();
        expect(screen.getByText('best this year 90')).toBeInTheDocument();

        rerender(
            <FitnessPanel
                trend={trend.map((point, i) =>
                    i === 89 ? { ...point, ctl: 40.2 } : point,
                )}
            />,
        );
        expect(screen.getByText('level since jan')).toBeInTheDocument();
    });

    it('swaps the label for a per-day readout while scrubbing', async () => {
        render(<FitnessPanel trend={pointsOverDays(30)} />);
        await screen.findByTestId('line-chart');

        const chart = {
            options: { plugins: { ...lastOptions!.plugins } },
            draw: vi.fn(),
            chartArea: { left: 0, right: 100 },
        };
        act(() => {
            lastOptions!.onHover!({}, [{ index: 5 }], chart);
        });

        expect(chart.options.plugins.fitnessOverlay!.cursorIndex).toBe(5);
        expect(chart.draw).toHaveBeenCalledOnce();

        expect(await screen.findByText(/jan 6 · load 41/)).toBeInTheDocument();
    });

    it('hands the deload index to the overlay when a deload date falls inside the trend', async () => {
        const annotations: FitnessChartAnnotations = {
            deload: ['2026-01-05'],
            race: ['2026-01-20'],
        };
        render(
            <FitnessPanel
                trend={pointsOverDays(30)}
                annotations={annotations}
            />,
        );

        expect(await screen.findByTestId('line-chart')).toBeInTheDocument();
        expect(lastOptions!.plugins!.fitnessOverlay!.deloadIndices).toEqual([
            4,
        ]);
    });

    it('sizes the chart in rem so it scales with the type step', () => {
        render(<FitnessPanel trend={pointsOverDays(10)} />);

        expect(screen.getByRole('img', { name: /now at/ })).toHaveClass(
            'h-[10.5rem]',
        );
    });

    it('mentions the current long-term load reading in the accessible summary', () => {
        const trend = pointsOverDays(10);
        render(<FitnessPanel trend={trend} />);

        expect(
            screen.getByRole('img', {
                name: new RegExp(
                    `now at ${Math.round(defined(trend.at(-1)).ctl)}`,
                ),
            }),
        ).toBeInTheDocument();
    });

    it('opts out of pull-to-refresh so a scrub is not read as a pull', () => {
        render(<FitnessPanel trend={pointsOverDays(10)} />);

        expect(screen.getByRole('img', { name: /now at/ })).toHaveAttribute(
            'data-no-pull-refresh',
        );
    });

    it('zooms on ctrl + wheel, leaving no range chip pressed', async () => {
        vi.spyOn(
            HTMLElement.prototype,
            'getBoundingClientRect',
        ).mockReturnValue(
            DOMRect.fromRect({ x: 0, y: 0, width: 300, height: 168 }),
        );
        render(<FitnessPanel trend={pointsOverDays(365)} />);
        await screen.findByTestId('line-chart');

        fireEvent.wheel(screen.getByRole('img', { name: /now at/ }), {
            deltaY: -100,
            clientX: 150,
            ctrlKey: true,
        });

        expect(defined(lastData!.datasets[0]).data.length).toBeLessThan(90);
        for (const button of screen.getAllByRole('button', {
            name: /^1[MY]$|^3M$/,
        })) {
            expect(button).toHaveAttribute('aria-pressed', 'false');
        }
        vi.restoreAllMocks();
    });

    it('marks today on the line, whichever range is shown', async () => {
        render(<FitnessPanel trend={pointsOverDays(365)} />);
        await screen.findByTestId('line-chart');

        const radii = defined(lastData!.datasets[0]).pointRadius;
        expect(radii.at(-1)).toBe(5);
        expect(radii.slice(0, -1).every((radius) => radius === 0)).toBe(true);
    });

    it('drops the scrub readout once the window moves', async () => {
        render(<FitnessPanel trend={pointsOverDays(365)} />);
        await screen.findByTestId('line-chart');
        const chart = {
            options: { plugins: { ...lastOptions!.plugins } },
            draw: vi.fn(),
            chartArea: { left: 0, right: 100 },
        };
        act(() => {
            lastOptions!.onHover!({}, [{ index: 5 }], chart);
        });
        expect(screen.getByText(/· load \d/)).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: '1M' }));

        expect(screen.queryByText(/· load \d/)).not.toBeInTheDocument();
    });
});

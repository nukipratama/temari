import { act, fireEvent, render, screen } from '@testing-library/react';
import { createElement } from 'react';
import { describe, expect, it, vi } from 'vitest';

import SupportedOverTime, {
    changeLine,
    stepLabels,
    tickStepSec,
    type SupportedHistory,
    type SupportedHistoryPoint,
} from './SupportedOverTime';

type ChartData = {
    datasets: Array<{
        label: string;
        data: number[];
        stepped?: boolean;
        borderDash?: number[];
    }>;
};
type ChartOptionsLike = {
    scales?: { y?: { reverse?: boolean } };
    onHover?: (
        event: unknown,
        elements: Array<{ index: number }>,
        chart: { chartArea: { left: number; right: number } },
    ) => void;
    plugins?: {
        supportedLabels?: {
            steps: Array<{ index: number; text: string }>;
            targetText: string;
            cursorIndex: number | null;
        };
    };
};

let lastData: ChartData | null = null;
let lastOptions: ChartOptionsLike | null = null;

vi.mock('react-chartjs-2', () => ({
    Line: (props: { data: ChartData; options?: ChartOptionsLike }) => {
        lastData = props.data;
        lastOptions = props.options ?? null;
        return createElement('div', { 'data-testid': 'line-chart' });
    },
}));

function point(
    date: string,
    supported: number,
    overrides: Partial<SupportedHistoryPoint> = {},
): SupportedHistoryPoint {
    return {
        date,
        supported_time_sec: supported,
        source: { distance_m: 5000, date: '2026-07-20' },
        new_source: false,
        ...overrides,
    };
}

function history(points: SupportedHistoryPoint[]): SupportedHistory {
    return { target_time_sec: 3000, points };
}

describe('changeLine', () => {
    it('reads a faster supported time as a gain since the first point', () => {
        expect(
            changeLine([point('2026-08-03', 3300), point('2026-10-04', 3105)]),
        ).toEqual({ text: '3:15 faster since aug 3', tone: 'faster' });
    });

    it('reads a slower supported time as a loss since the first point', () => {
        expect(
            changeLine([point('2026-08-03', 3300), point('2026-10-04', 3340)]),
        ).toEqual({ text: '0:40 slower since aug 3', tone: 'slower' });
    });

    it('reads an unchanged supported time as no change', () => {
        expect(
            changeLine([point('2026-08-03', 3300), point('2026-10-04', 3300)]),
        ).toEqual({ text: 'no change since aug 3', tone: 'same' });
    });
});

describe('stepLabels', () => {
    it('labels only the points whose source effort changed', () => {
        expect(
            stepLabels([
                point('2026-08-03', 3300),
                point('2026-08-04', 3290),
                point('2026-10-01', 3200, {
                    source: { distance_m: 10_000, date: '2026-10-01' },
                    new_source: true,
                }),
                point('2026-10-02', 3200, {
                    source: { distance_m: 10_000, date: '2026-10-01' },
                }),
            ]),
        ).toEqual([{ index: 2, text: '10K · oct 1' }]);
    });
});

describe('tickStepSec', () => {
    it('picks a whole-minute step giving at most four ticks', () => {
        expect(tickStepSec([3480, 4044, 3375])).toBe(300);
        expect(tickStepSec([1500, 1560])).toBe(30);
        expect(tickStepSec([10_000, 30_000])).toBe(3600);
    });
});

function openRow() {
    fireEvent.click(screen.getByRole('button', { name: /for 10K today/ }));
}

describe('SupportedOverTime', () => {
    it('states the supported time and its change in one row, in leaf-ink when faster, with the chart behind a tap', async () => {
        render(
            <SupportedOverTime
                history={history([
                    point('2026-08-03', 3300),
                    point('2026-10-04', 3105),
                ])}
                distanceM={10_000}
            />,
        );

        expect(screen.getByText('51:45 for 10K today')).toBeInTheDocument();
        expect(screen.getByText('3:15 faster since aug 3')).toHaveClass(
            'text-leaf-ink',
        );
        expect(screen.queryByTestId('line-chart')).not.toBeInTheDocument();
        openRow();
        expect(await screen.findByTestId('line-chart')).toBeInTheDocument();
    });

    it('marks a slower supported time in ember-ink', () => {
        render(
            <SupportedOverTime
                history={history([
                    point('2026-08-03', 3300),
                    point('2026-10-04', 3340),
                ])}
                distanceM={10_000}
            />,
        );

        expect(screen.getByText('0:40 slower since aug 3')).toHaveClass(
            'text-ember-ink',
        );
    });

    it('draws a stepped supported line with faster up, a dashed target, and the step labels', async () => {
        render(
            <SupportedOverTime
                history={history([
                    point('2026-08-03', 3300),
                    point('2026-10-01', 3200, {
                        source: { distance_m: 10_000, date: '2026-10-01' },
                        new_source: true,
                    }),
                ])}
                distanceM={10_000}
            />,
        );

        openRow();

        await screen.findByTestId('line-chart');
        expect(lastData!.datasets[0]).toMatchObject({
            label: 'supported',
            data: [3300, 3200],
            stepped: true,
        });
        expect(lastData!.datasets[1]).toMatchObject({
            label: 'your target',
            data: [3000, 3000],
            borderDash: [4, 4],
        });
        expect(lastOptions!.scales!.y!.reverse).toBe(true);
        expect(lastOptions!.plugins!.supportedLabels).toMatchObject({
            steps: [{ index: 1, text: '10K · oct 1' }],
            targetText: 'your target 50:00',
        });
    });

    it('is absent without a history', () => {
        const { container } = render(
            <SupportedOverTime history={null} distanceM={10_000} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('is absent with fewer than two days of history', () => {
        const { container } = render(
            <SupportedOverTime
                history={history([point('2026-10-04', 3105)])}
                distanceM={10_000}
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('zooms the season to its last month with the 1M chip, keeping only the step labels in view', async () => {
        const season = Array.from({ length: 60 }, (_, day) =>
            point(
                new Date(Date.UTC(2026, 7, 1 + day)).toISOString().slice(0, 10),
                3200 - day,
                { new_source: day === 5 || day === 50 },
            ),
        );
        render(
            <SupportedOverTime history={history(season)} distanceM={10_000} />,
        );
        openRow();
        await screen.findByTestId('line-chart');
        expect(lastData!.datasets[0]!.data).toHaveLength(60);
        expect(
            screen.getAllByRole('button').map((button) => button.textContent),
        ).toEqual([expect.stringContaining('for 10K today'), '1M', 'all']);

        fireEvent.click(screen.getByRole('button', { name: '1M' }));

        expect(lastData!.datasets[0]!.data).toHaveLength(30);
        expect(
            lastOptions!.plugins!.supportedLabels!.steps.map(
                (step) => step.index,
            ),
        ).toEqual([20]);
        expect(
            screen.getByRole('slider', { name: /over 30 days/ }),
        ).toHaveAttribute('data-no-pull-refresh');
    });

    it('zooms on ctrl + wheel over the plot the chart reports', async () => {
        vi.spyOn(
            HTMLElement.prototype,
            'getBoundingClientRect',
        ).mockReturnValue(
            DOMRect.fromRect({ x: 0, y: 0, width: 360, height: 152 }),
        );
        const season = Array.from({ length: 60 }, (_, day) =>
            point(
                new Date(Date.UTC(2026, 7, 1 + day)).toISOString().slice(0, 10),
                3200 - day,
            ),
        );
        render(
            <SupportedOverTime history={history(season)} distanceM={10_000} />,
        );
        openRow();
        await screen.findByTestId('line-chart');
        lastOptions!.onHover!({}, [], { chartArea: { left: 40, right: 340 } });

        fireEvent.wheel(screen.getByRole('slider', { name: /over 60 days/ }), {
            deltaY: -100,
            clientX: 190,
            ctrlKey: true,
        });

        expect(lastData!.datasets[0]!.data.length).toBeLessThan(60);
        vi.restoreAllMocks();
    });

    it('offers no range chips on a season shorter than a month', async () => {
        render(
            <SupportedOverTime
                history={history([
                    point('2026-10-01', 3200),
                    point('2026-10-02', 3100),
                ])}
                distanceM={10_000}
            />,
        );
        openRow();
        await screen.findByTestId('line-chart');

        expect(
            screen.queryByRole('group', { name: 'chart range' }),
        ).not.toBeInTheDocument();
        expect(screen.getAllByRole('button')).toHaveLength(1);
    });

    describe('scrub', () => {
        const season = Array.from({ length: 10 }, (_, day) =>
            point(
                new Date(Date.UTC(2026, 9, 1 + day)).toISOString().slice(0, 10),
                3200 - day * 10,
                { source: { distance_m: 10000, date: '2026-09-20' } },
            ),
        );
        const plot = { chartArea: { left: 40, right: 340 } };

        it('shows the day under the pointer in a tooltip, with its cursor on the line', async () => {
            render(
                <SupportedOverTime
                    history={history(season)}
                    distanceM={10_000}
                />,
            );
            openRow();
            await screen.findByTestId('line-chart');

            act(() => lastOptions!.onHover!({}, [{ index: 3 }], plot));

            expect(
                screen.getByText('oct 4 · 52:50 · 10K, sep 20'),
            ).toBeInTheDocument();
            expect(lastOptions!.plugins!.supportedLabels!.cursorIndex).toBe(3);
            expect(screen.getByRole('slider')).toHaveAttribute(
                'aria-valuetext',
                'oct 4: 52:50, resting on the 10K of sep 20',
            );

            act(() => lastOptions!.onHover!({}, [], plot));
            expect(screen.queryByText(/oct 4 ·/)).not.toBeInTheDocument();
        });

        it('steps through the days with the arrow keys and closes with Escape', async () => {
            render(
                <SupportedOverTime
                    history={history(season)}
                    distanceM={10_000}
                />,
            );
            openRow();
            await screen.findByTestId('line-chart');
            const chart = screen.getByRole('slider');
            expect(chart).toHaveAttribute('aria-valuemax', '9');

            fireEvent.keyDown(chart, { key: 'ArrowLeft' });
            expect(screen.getByText(/^oct 9 · 52:00/)).toBeInTheDocument();
            expect(chart).toHaveAttribute('aria-valuenow', '8');

            fireEvent.keyDown(chart, { key: 'ArrowRight' });
            fireEvent.keyDown(chart, { key: 'ArrowRight' });
            expect(screen.getByText(/^oct 10 · 51:50/)).toBeInTheDocument();

            fireEvent.keyDown(chart, { key: 'Escape' });
            expect(screen.queryByText(/^oct 10 ·/)).not.toBeInTheDocument();
        });

        it('keeps a keyboard pick when the chart replays the last pointer event after an update', async () => {
            render(
                <SupportedOverTime
                    history={history(season)}
                    distanceM={10_000}
                />,
            );
            openRow();
            await screen.findByTestId('line-chart');
            const resting = {};
            act(() => lastOptions!.onHover!(resting, [{ index: 3 }], plot));

            fireEvent.keyDown(screen.getByRole('slider'), { key: 'ArrowLeft' });
            act(() => lastOptions!.onHover!(resting, [{ index: 3 }], plot));

            expect(screen.getByText(/^oct 3 · 53:00/)).toBeInTheDocument();
        });

        it('brings a day stepped to past the left edge of the zoom into view', async () => {
            const long = Array.from({ length: 60 }, (_, day) =>
                point(
                    new Date(Date.UTC(2026, 7, 1 + day))
                        .toISOString()
                        .slice(0, 10),
                    3200 - day,
                ),
            );
            render(
                <SupportedOverTime
                    history={history(long)}
                    distanceM={10_000}
                />,
            );
            openRow();
            await screen.findByTestId('line-chart');
            fireEvent.click(screen.getByRole('button', { name: '1M' }));
            act(() => lastOptions!.onHover!({}, [{ index: 0 }], plot));
            expect(screen.getByText(/^aug 31 ·/)).toBeInTheDocument();

            fireEvent.keyDown(screen.getByRole('slider'), { key: 'ArrowLeft' });

            expect(screen.getByText(/^aug 30 ·/)).toBeInTheDocument();
            expect(lastOptions!.plugins!.supportedLabels!.cursorIndex).toBe(0);
        });

        it('closes the tooltip on a click outside the chart', async () => {
            render(
                <SupportedOverTime
                    history={history(season)}
                    distanceM={10_000}
                />,
            );
            openRow();
            await screen.findByTestId('line-chart');
            fireEvent.keyDown(screen.getByRole('slider'), { key: 'ArrowLeft' });

            fireEvent.click(document.body);

            expect(screen.queryByText(/^oct 9 ·/)).not.toBeInTheDocument();
        });

        it('drops the picked day while two fingers pinch', async () => {
            render(
                <SupportedOverTime
                    history={history(season)}
                    distanceM={10_000}
                />,
            );
            openRow();
            await screen.findByTestId('line-chart');
            const chart = screen.getByRole('slider');
            act(() => lastOptions!.onHover!({}, [{ index: 2 }], plot));
            fireEvent.pointerDown(chart, { pointerId: 1, clientX: 100 });
            fireEvent.pointerDown(chart, { pointerId: 2, clientX: 200 });

            act(() => lastOptions!.onHover!({}, [{ index: 3 }], plot));

            expect(screen.queryByText(/^oct \d+ ·/)).not.toBeInTheDocument();
            fireEvent.pointerUp(window, { pointerId: 1 });
            fireEvent.pointerUp(window, { pointerId: 2 });
        });
    });
});

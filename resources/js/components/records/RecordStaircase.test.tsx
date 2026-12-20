import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import RecordStaircase, {
    type FormWeek,
    type RecordStep,
} from './RecordStaircase';

const STEPS: RecordStep[] = [
    { value_sec: 3600, set_at: '2026-03-01', activity_id: 11, gain_sec: null },
    { value_sec: 3400, set_at: '2026-05-01', activity_id: 12, gain_sec: 200 },
];

const APRIL_BEST: FormWeek = {
    week: '2026-04-06',
    date: '2026-04-06',
    value_sec: 3550,
    activity_id: 21,
};

function mockChartRect() {
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue({
        width: 332,
        height: 160,
        left: 0,
        right: 332,
        top: 0,
        bottom: 160,
        x: 0,
        y: 0,
        toJSON: () => ({}),
    });
}

function renderChart(
    overrides: Partial<Parameters<typeof RecordStaircase>[0]> = {},
) {
    return render(
        <RecordStaircase
            steps={STEPS}
            form={[APRIL_BEST]}
            goalSec={null}
            kind="distance"
            today="2026-06-01"
            {...overrides}
        />,
    );
}

function tooltipLeft(container: HTMLElement): number {
    const tip = container.querySelector<HTMLElement>('[data-chart-tip]');
    if (tip === null) throw new Error('expected an open tooltip');

    return Number.parseFloat(tip.style.left);
}

afterEach(() => {
    vi.restoreAllMocks();
});

describe('RecordStaircase', () => {
    it('is one slider over every run, with no link to a run until one is picked', () => {
        renderChart();

        const chart = screen.getByRole('slider');
        expect(chart).toHaveAttribute('aria-valuemin', '0');
        expect(chart).toHaveAttribute('aria-valuemax', '2');
        expect(chart).toHaveAttribute('aria-valuenow', '2');
        expect(chart).not.toHaveAttribute('aria-valuetext');
        expect(chart).toHaveAttribute('data-no-pull-refresh');
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('picks the point under a tap, and only its tooltip opens the run', () => {
        mockChartRect();
        renderChart();

        fireEvent.pointerDown(screen.getByRole('slider'), {
            clientX: 131,
            clientY: 47,
            pointerId: 1,
            pointerType: 'touch',
        });

        expect(screen.getByText('6 apr 2026 · 59:10')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'open run →' }),
        ).toHaveAttribute('href', '/activities/21');
    });

    it('ignores the click of a tap that opened the tooltip under the finger', () => {
        mockChartRect();
        renderChart();

        fireEvent.pointerDown(screen.getByRole('slider'), {
            clientX: 131,
            clientY: 47,
            pointerId: 1,
            pointerType: 'touch',
        });
        const link = screen.getByRole('link', { name: 'open run →' });

        expect(fireEvent.click(link, { detail: 1 })).toBe(false);
    });

    it('opens the run from a press that starts on the link, or from the keyboard', () => {
        mockChartRect();
        renderChart();
        fireEvent.pointerDown(screen.getByRole('slider'), {
            clientX: 131,
            clientY: 47,
            pointerId: 1,
            pointerType: 'touch',
        });
        const link = screen.getByRole('link', { name: 'open run →' });

        expect(fireEvent.click(link, { detail: 0 })).toBe(true);

        fireEvent.pointerDown(link, { pointerId: 2, pointerType: 'touch' });
        expect(fireEvent.click(link, { detail: 1 })).toBe(true);
    });

    it('picks the nearest marker on the screen, not the nearest date', () => {
        mockChartRect();
        renderChart({
            form: [{ ...APRIL_BEST, week: '2026-04-27', date: '2026-05-02' }],
        });

        fireEvent.pointerDown(screen.getByRole('slider'), {
            clientX: 221.7,
            clientY: 146,
            pointerId: 1,
            pointerType: 'touch',
        });

        expect(screen.getByText('1 may 2026 · PR · 56:40')).toBeInTheDocument();
    });

    it('moves between runs in date order with the arrow keys, tagging each record', () => {
        renderChart();
        const chart = screen.getByRole('slider');

        fireEvent.keyDown(chart, { key: 'ArrowRight' });
        expect(screen.getByText('1 may 2026 · PR · 56:40')).toBeInTheDocument();
        expect(chart).toHaveAttribute(
            'aria-valuetext',
            '1 may 2026: 56:40, personal record',
        );

        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        expect(screen.getByText('6 apr 2026 · 59:10')).toBeInTheDocument();
        expect(chart).toHaveAttribute(
            'aria-valuetext',
            '6 apr 2026: 59:10, best that week',
        );

        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        expect(
            screen.getByText('1 mar 2026 · PR · 1:00:00'),
        ).toBeInTheDocument();
        expect(chart).toHaveAttribute('aria-valuenow', '0');
    });

    it('picks on mouse hover alone, and ignores a touch move that never touched down', () => {
        mockChartRect();
        renderChart();
        const chart = screen.getByRole('slider');

        fireEvent.pointerMove(chart, {
            clientX: 131,
            clientY: 47,
            pointerId: 1,
            pointerType: 'touch',
        });
        expect(screen.queryByText(/59:10/)).not.toBeInTheDocument();

        fireEvent.pointerMove(chart, {
            clientX: 131,
            clientY: 47,
            pointerId: 1,
            pointerType: 'mouse',
        });
        expect(screen.getByText('6 apr 2026 · 59:10')).toBeInTheDocument();
    });

    it('keeps the pick while the pointer crosses its tooltip to the run link', () => {
        mockChartRect();
        renderChart();
        const chart = screen.getByRole('slider');
        fireEvent.keyDown(chart, { key: 'ArrowRight' });

        fireEvent.pointerMove(screen.getByText(/1 may 2026/), {
            clientX: 131,
            clientY: 47,
            pointerId: 1,
            pointerType: 'mouse',
        });

        expect(screen.getByText('1 may 2026 · PR · 56:40')).toBeInTheDocument();
    });

    it('closes the tooltip with Escape and on a click outside the chart', () => {
        renderChart();
        const chart = screen.getByRole('slider');

        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        fireEvent.keyDown(chart, { key: 'Escape' });
        expect(screen.queryByText(/59:10/)).not.toBeInTheDocument();

        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        fireEvent.click(document.body);
        expect(screen.queryByText(/59:10/)).not.toBeInTheDocument();
    });

    it("places a week's dot on the day its best was run, not on the monday", () => {
        mockChartRect();
        const { container } = renderChart({
            steps: [STEPS[0]!],
            form: [
                {
                    week: '2026-03-02',
                    date: '2026-03-04',
                    value_sec: 3650,
                    activity_id: 31,
                },
            ],
            today: '2026-03-11',
        });

        fireEvent.keyDown(screen.getByRole('slider'), { key: 'ArrowRight' });

        expect(tooltipLeft(container)).toBeCloseTo(96 + 6);
    });

    it("counts a record run's own weekly best as the record, not a second stop", () => {
        renderChart({
            form: [
                {
                    ...APRIL_BEST,
                    date: '2026-05-01',
                    value_sec: 3400,
                    activity_id: 12,
                },
            ],
        });

        expect(screen.getByRole('slider')).toHaveAttribute(
            'aria-valuemax',
            '1',
        );
    });

    it('leaves a record whose run is gone without a run link', () => {
        renderChart({ steps: [{ ...STEPS[0]!, activity_id: null }], form: [] });

        fireEvent.keyDown(screen.getByRole('slider'), { key: 'ArrowLeft' });

        expect(
            screen.getByText('1 mar 2026 · PR · 1:00:00'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('labels the goal line in the record unit and spans from the first record to today', () => {
        renderChart({ form: [], goalSec: 290, kind: 'pace' });

        expect(screen.getByText('goal 4:50')).toBeInTheDocument();
        expect(screen.getByText('1 mar 2026')).toBeInTheDocument();
        expect(screen.getByText('today')).toBeInTheDocument();
    });

    it('zooms to the last three months with its chip, dropping the runs before it', () => {
        renderChart();
        const chart = screen.getByRole('slider');
        expect(screen.getByRole('button', { name: 'all' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );

        fireEvent.click(screen.getByRole('button', { name: '3M' }));

        expect(screen.getByText('3 mar 2026')).toBeInTheDocument();
        expect(screen.getByText('today')).toBeInTheDocument();
        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        fireEvent.keyDown(chart, { key: 'ArrowLeft' });
        expect(
            screen.getByText('1 mar 2026 · PR · 1:00:00'),
        ).toBeInTheDocument();
        expect(screen.getByText('1 mar 2026')).toBeInTheDocument();
        expect(screen.queryByText('today')).not.toBeInTheDocument();
    });

    it('zooms in around the picked run with + and back out with 0', () => {
        renderChart();
        const chart = screen.getByRole('slider');
        fireEvent.keyDown(chart, { key: 'ArrowLeft' });

        fireEvent.keyDown(chart, { key: '+' });

        expect(screen.queryByText('today')).not.toBeInTheDocument();
        expect(screen.getByText('6 apr 2026 · 59:10')).toBeInTheDocument();
        for (const button of screen.getAllByRole('button')) {
            expect(button).toHaveAttribute('aria-pressed', 'false');
        }

        fireEvent.keyDown(chart, { key: '0' });
        expect(screen.getByText('1 mar 2026')).toBeInTheDocument();
        expect(screen.getByText('today')).toBeInTheDocument();
    });

    it('zooms in around the pointer on ctrl + wheel', () => {
        mockChartRect();
        renderChart();

        fireEvent.wheel(screen.getByRole('slider'), {
            deltaY: -100,
            clientX: 166,
            ctrlKey: true,
        });

        expect(screen.queryByText('1 mar 2026')).not.toBeInTheDocument();
        expect(screen.queryByText('today')).not.toBeInTheDocument();
    });

    it('closes the tooltip when a second finger turns the touch into a pinch', () => {
        mockChartRect();
        renderChart();
        const chart = screen.getByRole('slider');
        fireEvent.pointerDown(chart, {
            clientX: 131,
            clientY: 47,
            pointerId: 1,
            pointerType: 'touch',
        });

        fireEvent.pointerDown(
            screen.getByRole('link', { name: 'open run →' }),
            { clientX: 140, clientY: 20, pointerId: 2, pointerType: 'touch' },
        );

        expect(screen.queryByRole('link')).not.toBeInTheDocument();
        fireEvent.pointerUp(window, { pointerId: 1 });
        fireEvent.pointerUp(window, { pointerId: 2 });
    });

    it('draws nothing without a record', () => {
        const { container } = renderChart({ steps: [], form: [] });

        expect(container).toBeEmptyDOMElement();
    });
});

import 'vitest-canvas-mock';
import { act, render, waitFor } from '@testing-library/react';
import { Chart } from 'chart.js';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { defined } from '@/test/defined';

import SupportedPanel, { type SupportedHistoryPoint } from './SupportedPanel';

vi.unmock('react-chartjs-2');

const CHAR_WIDTH = 6;
const LABEL_HEIGHT = 12;
const TARGET_SEC = 3000;
const TARGET_TEXT = 'your target 50:00';

beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        },
    );
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(
        DOMRect.fromRect({ x: 0, y: 0, width: 600, height: 168 }),
    );
});

afterEach(() => {
    vi.restoreAllMocks();
});

function season(times: number[], newSourceAt: number): SupportedHistoryPoint[] {
    return times.map((time, i) => ({
        date: `2026-10-${String(i + 1).padStart(2, '0')}`,
        supported_time_sec: time,
        source: { distance_m: 5000, date: '2026-10-01' },
        new_source: i === newSourceAt,
    }));
}

async function drawnLabels(points: SupportedHistoryPoint[]) {
    const { container } = render(
        <SupportedPanel
            history={{ target_time_sec: TARGET_SEC, points }}
            distanceM={10_000}
        />,
    );
    const chart = await waitFor(() => {
        const canvas = container.querySelector('canvas');
        expect(canvas).not.toBeNull();
        return defined(Chart.getChart(canvas as HTMLCanvasElement));
    });

    const boxes = new Map<string, { left: number; top: number }>();
    vi.spyOn(chart.ctx, 'measureText').mockImplementation(
        (text) => ({ width: text.length * CHAR_WIDTH }) as TextMetrics,
    );
    vi.spyOn(chart.ctx, 'fillText').mockImplementation(function (
        this: CanvasRenderingContext2D,
        text,
        x,
        y,
    ) {
        boxes.set(text, {
            left: x,
            top: this.textBaseline === 'top' ? y : y - LABEL_HEIGHT,
        });
    });
    act(() => chart.draw());

    return { chart, boxes };
}

describe('SupportedPanel labels on a real Chart.js canvas', () => {
    it.each([
        ['on the target', 3000],
        ['just past the target', 2990],
        ['just short of the target', 3010],
        ['well short of the target', 3300],
    ])(
        'keeps the target label clear of a season that opens %s',
        async (_, first) => {
            const { boxes } = await drawnLabels(
                season([first, first, first, first, 2800], 4),
            );

            const target = defined(boxes.get(TARGET_TEXT));
            const opening = defined(
                boxes.get(
                    `${Math.floor(first / 60)}:${String(first % 60).padStart(2, '0')}`,
                ),
            );
            expect(Math.abs(target.top - opening.top)).toBeGreaterThanOrEqual(
                LABEL_HEIGHT,
            );
        },
    );

    it("keeps today's label off its own step where it hangs below the line", async () => {
        const { chart, boxes } = await drawnLabels(
            season([3300, 3300, 3300, 3300, 3020], 4),
        );

        const x = defined(chart.scales.x).getPixelForValue(4);
        const today = defined(boxes.get('50:20'));
        expect(today.top).toBeGreaterThan(
            defined(chart.scales.y).getPixelForValue(3020),
        );
        expect(today.left + '50:20'.length * CHAR_WIDTH).toBeLessThan(x);
    });
});

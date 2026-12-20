import type { Chart, Plugin } from 'chart.js';

import { useMemo, useRef } from 'react';

import ChartRangeChips from '@/components/collection/ChartRangeChips';
import DeferredLine from '@/components/collection/DeferredLine';
import Eyebrow from '@/components/ui/Eyebrow';
import { useChartZoom } from '@/hooks/useChartZoom';
import { useIsDarkGround } from '@/hooks/useIsDarkGround';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { CHART_GROUND, PALETTE } from '@/lib/chartTokens';
import { cn } from '@/lib/cn';
import { formatDurationHMS, formatNaiveMonthDayId } from '@/lib/pace';
import { raceDistanceLabel } from '@/lib/raceGoal';

const NO_POINTS: ReadonlyArray<SupportedHistoryPoint> = [];
const MIN_SPAN_DAYS = 7;

export interface SupportedHistoryPoint {
    date: string;
    supported_time_sec: number;
    /** The effort the supported time rests on that day. */
    source: { distance_m: number; date: string } | null;
    /** True when this day's effort differs from the day before's. */
    new_source: boolean;
}

export interface SupportedHistory {
    target_time_sec: number;
    /** Daily snapshots for the current race within its season, oldest first. */
    points: ReadonlyArray<SupportedHistoryPoint>;
}

interface SupportedOverTimeProps {
    history: SupportedHistory | null;
    className?: string;
}

export interface StepLabel {
    index: number;
    text: string;
}

/** "10K · oct 1" at each day whose source effort changed. */
export function stepLabels(
    points: ReadonlyArray<SupportedHistoryPoint>,
): StepLabel[] {
    return points.flatMap((point, index) =>
        point.new_source && point.source !== null
            ? [
                  {
                      index,
                      text: `${raceDistanceLabel(point.source.distance_m)} · ${formatNaiveMonthDayId(point.source.date)}`,
                  },
              ]
            : [],
    );
}

/** "3:15 faster since aug 3", "… slower since …", or "no change since …". */
export function changeLine(points: ReadonlyArray<SupportedHistoryPoint>): {
    text: string;
    tone: 'faster' | 'slower' | 'same';
} {
    const first = points[0];
    const latest = points.at(-1);
    if (first === undefined || latest === undefined) {
        return { text: '', tone: 'same' };
    }
    const since = formatNaiveMonthDayId(first.date);
    const gain = first.supported_time_sec - latest.supported_time_sec;

    if (gain > 0) {
        return {
            text: `${formatDurationHMS(gain)} faster since ${since}`,
            tone: 'faster',
        };
    }
    if (gain < 0) {
        return {
            text: `${formatDurationHMS(-gain)} slower since ${since}`,
            tone: 'slower',
        };
    }

    return { text: `no change since ${since}`, tone: 'same' };
}

const TONE_CLASS = {
    faster: 'text-leaf-ink',
    slower: 'text-ember-ink',
    same: 'text-text-3',
} as const;

interface SupportedLabelsOptions {
    steps: StepLabel[];
    stepColor: string;
    targetText: string;
    targetColor: string;
}

function labelsOf(chart: Chart): SupportedLabelsOptions | undefined {
    return (
        chart.options.plugins as { supportedLabels?: SupportedLabelsOptions }
    ).supportedLabels;
}

const LABEL_HEIGHT = 12;

/**
 * Draws "your target m:ss" over the dashed target and each step's effort
 * above its point, or below and to the right where it would cross the target.
 */
const supportedLabelsPlugin: Plugin<'line'> = {
    id: 'supportedLabels',
    afterDatasetsDraw(chart) {
        const labels = labelsOf(chart);
        if (!labels) return;

        const { ctx, chartArea, scales } = chart;
        const { x: xScale, y: yScale } = scales;
        if (!xScale || !yScale) return;
        const family = getComputedStyle(chart.canvas).fontFamily;
        const supported = chart.data.datasets[0]?.data as number[];
        const targetY = yScale.getPixelForValue(
            chart.data.datasets[1]?.data[0] as number,
        );

        ctx.save();
        ctx.font = `10px ${family}`;
        ctx.textBaseline = 'bottom';
        ctx.fillStyle = labels.targetColor;
        ctx.textAlign = 'left';
        ctx.fillText(labels.targetText, chartArea.left + 2, targetY - 3);

        ctx.font = `600 10px ${family}`;
        ctx.fillStyle = labels.stepColor;
        for (const step of labels.steps) {
            const value = supported[step.index];
            if (value === undefined) continue;
            const x = xScale.getPixelForValue(step.index);
            const y = yScale.getPixelForValue(value);
            const width = ctx.measureText(step.text).width;
            const above = y - 4;
            const crossesTarget =
                targetY > above - LABEL_HEIGHT - 2 && targetY < above + 2;

            if (crossesTarget) {
                ctx.textBaseline = 'top';
                ctx.textAlign =
                    x + 4 + width > chartArea.right ? 'right' : 'left';
                ctx.fillText(
                    step.text,
                    ctx.textAlign === 'left' ? x + 4 : x - 4,
                    y + 4,
                );
                continue;
            }

            ctx.textBaseline = 'bottom';
            ctx.textAlign =
                x + width / 2 > chartArea.right
                    ? 'right'
                    : x - width / 2 < chartArea.left
                      ? 'left'
                      : 'center';
            ctx.fillText(step.text, x, above);
        }
        ctx.restore();
    },
};

const TICK_STEPS_SEC = [30, 60, 120, 300, 600, 900, 1800, 3600];

/** A whole-minute (or half-minute) tick step giving at most four ticks across the values. */
export function tickStepSec(values: ReadonlyArray<number>): number {
    const span = Math.max(...values) - Math.min(...values);

    return TICK_STEPS_SEC.find((step) => span / step <= 4) ?? 3600;
}

const CHART_PLUGINS = [supportedLabelsPlugin];

/**
 * "supported over time" follows "vs race day": the supported time at the
 * current race's distance across the season, as a stepped line where faster
 * is up, the target as a dashed reference, and a label wherever the effort it
 * rests on changed. 1M/3M/all chips, pinch and ctrl + wheel zoom the season
 * (see useChartZoom); the headline keeps reading the whole season. Absent
 * without a race, a supported time, or two days of history.
 */
export default function SupportedOverTime({
    history,
    className,
}: Readonly<SupportedOverTimeProps>) {
    const isDark = useIsDarkGround();
    const ground = isDark ? CHART_GROUND.dark : CHART_GROUND.light;
    const reducedMotion = useReducedMotion();
    const points = history?.points ?? NO_POINTS;
    const target = history?.target_time_sec ?? 0;
    const chartRef = useRef<HTMLDivElement>(null);
    const plotRef = useRef<{ left: number; right: number } | null>(null);
    const full = useMemo(
        () => ({ start: 0, end: Math.max(points.length - 1, 1) }),
        [points.length],
    );
    const zoom = useChartZoom({
        target: chartRef,
        full,
        minSpan: MIN_SPAN_DAYS,
        rememberKey: 'zoom:supported',
        enabled: history !== null && points.length >= 2,
        xFraction: (clientX) => {
            const rect = chartRef.current?.getBoundingClientRect();
            const width = rect?.width ?? 0;
            const plot = plotRef.current ?? { left: 0, right: width };
            return (
                (clientX - (rect?.left ?? 0) - plot.left) /
                (plot.right - plot.left || 1)
            );
        },
    });
    const from =
        zoom.window.start > full.start ? Math.floor(zoom.window.start) + 1 : 0;
    const to = Math.floor(zoom.window.end) + 1;
    const visible = useMemo(() => points.slice(from, to), [points, from, to]);

    const data = useMemo(
        () => ({
            labels: visible.map((p) => formatNaiveMonthDayId(p.date)),
            datasets: [
                {
                    label: 'supported',
                    data: visible.map((p) => p.supported_time_sec),
                    borderColor: PALETTE.leaf,
                    backgroundColor: 'transparent',
                    borderWidth: 2,
                    pointRadius: visible.map((p) => (p.new_source ? 3 : 0)),
                    pointBackgroundColor: PALETTE.leaf,
                    pointBorderColor: ground.pointBorder,
                    stepped: true,
                    fill: false,
                },
                {
                    label: 'your target',
                    data: visible.map(() => target),
                    borderColor: ground.secondaryLine,
                    borderDash: [4, 4],
                    borderWidth: 1.5,
                    pointRadius: 0,
                    fill: false,
                },
            ],
        }),
        [visible, target, ground],
    );

    const steps = useMemo(() => stepLabels(visible), [visible]);
    const yStep = useMemo(
        () =>
            tickStepSec([...visible.map((p) => p.supported_time_sec), target]),
        [visible, target],
    );

    const options = useMemo(
        () => ({
            responsive: true,
            maintainAspectRatio: false,
            animation: reducedMotion
                ? (false as const)
                : { duration: 900, easing: 'easeOutQuart' as const },
            layout: { padding: { top: 16 } },
            onHover: (_event: unknown, _elements: unknown, chart: Chart) => {
                plotRef.current = {
                    left: chart.chartArea.left,
                    right: chart.chartArea.right,
                };
            },
            plugins: {
                legend: { display: false },
                tooltip: { enabled: false },
                supportedLabels: {
                    steps,
                    stepColor: ground.leafInk,
                    targetText: `your target ${formatDurationHMS(target)}`,
                    targetColor: ground.secondaryLine,
                },
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: {
                        color: ground.tick,
                        font: { size: 9 },
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 5,
                    },
                    border: { display: false },
                },
                y: {
                    reverse: true,
                    grace: '10%',
                    grid: { color: ground.grid },
                    ticks: {
                        color: ground.tick,
                        font: { size: 10 },
                        stepSize: yStep,
                        callback: (value: number | string) =>
                            formatDurationHMS(Number(value)),
                    },
                    border: { display: false },
                },
            },
        }),
        [ground, reducedMotion, steps, target, yStep],
    );

    const latest = points.at(-1);
    if (history === null || points.length < 2 || latest === undefined) {
        return null;
    }

    const change = changeLine(points);

    return (
        <section className={className}>
            <Eyebrow as="h2" token="small" tone="ink-2">
                Supported over time
            </Eyebrow>
            <div className="mt-3 flex items-baseline justify-between gap-2">
                <p className="flex min-w-0 flex-wrap items-baseline gap-x-2 font-mono tabular-nums">
                    <span className="text-stat-sm font-bold text-foreground">
                        {formatDurationHMS(latest.supported_time_sec)}
                    </span>
                    <span className={cn('text-xs', TONE_CLASS[change.tone])}>
                        {change.text}
                    </span>
                </p>
                <ChartRangeChips
                    ranges={['1M', '3M']}
                    full={full}
                    window={zoom.window}
                    onChange={zoom.show}
                />
            </div>
            <div
                ref={chartRef}
                role="img"
                aria-label={`supported time over ${visible.length} days, now ${formatDurationHMS(latest.supported_time_sec)}, against your target of ${formatDurationHMS(target)}.`}
                className="mt-2 h-[9.5rem]"
                style={{ touchAction: 'pan-y' }}
                data-no-pull-refresh
            >
                <DeferredLine
                    data={data}
                    options={options}
                    plugins={CHART_PLUGINS}
                    updateMode="none"
                />
            </div>
        </section>
    );
}

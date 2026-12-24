import type { ActiveElement, Chart, ChartEvent, Plugin } from 'chart.js';

import { type ReactNode, useMemo, useRef, useState } from 'react';

import type { FormStatus } from '@/types/inertia';

import ChartRangeChips, {
    RANGE_DAYS,
} from '@/components/collection/ChartRangeChips';
import DeferredLine from '@/components/collection/DeferredLine';
import MetricExplainer from '@/components/MetricExplainer';
import EffortHero from '@/components/temari/EffortHero';
import { useChartZoom } from '@/hooks/useChartZoom';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { CHART_GROUND, PALETTE } from '@/lib/chartTokens';
import { trailingWindow } from '@/lib/chartZoom';
import { ID_MONTH_SHORT, formatNaiveMonthDayId } from '@/lib/pace';

export interface FitnessTrendPoint {
    date: string;
    atl: number;
    ctl: number;
    /** TrainingLoad::formStatus() for this day, stamped server-side; null during the 42-day warm-up. */
    form_status: FormStatus | null;
}

export interface FitnessChartAnnotations {
    /** Dates (Y-m-d) whose plan phase was a deload week. */
    deload: ReadonlyArray<string>;
    /** Dates (Y-m-d) of a race session. */
    race: ReadonlyArray<string>;
}

const NO_ANNOTATIONS: FitnessChartAnnotations = { deload: [], race: [] };

interface FitnessPanelProps {
    /** The full 365-day series ({@link FitnessTrendPoint}), oldest first. */
    trend: ReadonlyArray<FitnessTrendPoint>;
    /** Only the deload marker is drawn here; the race has its own line on the page. */
    annotations?: FitnessChartAnnotations;
    /** Temari's line, under the figure. */
    voice?: ReactNode;
    action?: ReactNode;
}

interface FitnessOverlayOptions {
    deloadIndices: number[];
    deloadColor: string;
    cursorIndex: number | null;
    cursorColor: string;
}

function overlayOf(chart: Chart): FitnessOverlayOptions | undefined {
    return (chart.options.plugins as { fitnessOverlay?: FitnessOverlayOptions })
        .fitnessOverlay;
}

function strokeVerticalAt(
    chart: Chart,
    index: number,
    color: string,
    lineWidth: number,
    dash: number[] = [],
): void {
    const { ctx, chartArea, scales } = chart;
    if (!scales.x) return;
    const x = scales.x.getPixelForValue(index);
    ctx.save();
    ctx.strokeStyle = color;
    ctx.lineWidth = lineWidth;
    ctx.setLineDash(dash);
    ctx.beginPath();
    ctx.moveTo(x, chartArea.top);
    ctx.lineTo(x, chartArea.bottom);
    ctx.stroke();
    ctx.restore();
}

/** Draws a dashed line at each deload week and the scrub cursor the readout points at. */
const fitnessOverlayPlugin: Plugin<'line'> = {
    id: 'fitnessOverlay',
    afterDatasetsDraw(chart) {
        const overlay = overlayOf(chart);
        if (!overlay) return;

        overlay.deloadIndices.forEach((index) =>
            strokeVerticalAt(chart, index, overlay.deloadColor, 1, [3, 2]),
        );
        if (overlay.cursorIndex !== null) {
            strokeVerticalAt(
                chart,
                overlay.cursorIndex,
                overlay.cursorColor,
                1.5,
            );
        }
    },
};

const CHART_PLUGINS = [fitnessOverlayPlugin];

const MIN_SPAN_DAYS = 7;

/** The hero block is dark on both grounds, so its chart is too. */
const GROUND = CHART_GROUND.dark;

/** "jul" — the short month a date falls in, for the headline's "since jul". */
function monthShort(iso: string): string {
    const month = Number(iso.slice(5, 7)) - 1;
    return ID_MONTH_SHORT[month] ?? '';
}

/** The change since the window opened and the year's best, on the numbers as they are shown. */
function loadFacts(
    trend: ReadonlyArray<FitnessTrendPoint>,
    now: number,
    start: FitnessTrendPoint | undefined,
): string[] {
    const facts: string[] = [];
    if (start !== undefined) {
        const change = Math.round(now) - Math.round(start.ctl);
        const since = `since ${monthShort(start.date)}`;
        facts.push(
            change === 0
                ? `level ${since}`
                : `${change > 0 ? '+' : '−'}${Math.abs(change)} ${since}`,
        );
    }
    const best = Math.round(Math.max(...trend.map((point) => point.ctl)));
    facts.push(
        Math.round(now) >= best ? 'best this year' : `best this year ${best}`,
    );

    return facts;
}

/**
 * Long-term load as Trends' hero: one line over the last 1M, 3M (default) or
 * 1Y, with pinch and ctrl + wheel zoom (see useChartZoom), the value now as the
 * figure, and a scrub cursor that swaps the label for that day's reading. Zoom
 * redraws without a tween, so a pinch tracks the fingers.
 */
export default function FitnessPanel({
    trend,
    annotations = NO_ANNOTATIONS,
    voice,
    action,
}: Readonly<FitnessPanelProps>) {
    const reducedMotion = useReducedMotion();

    const chartRef = useRef<HTMLDivElement>(null);
    const plotRef = useRef<{ left: number; right: number } | null>(null);
    const full = useMemo(
        () => ({ start: 0, end: Math.max(trend.length - 1, 1) }),
        [trend.length],
    );
    const zoom = useChartZoom({
        target: chartRef,
        full,
        minSpan: MIN_SPAN_DAYS,
        rememberKey: 'zoom:fitness',
        enabled: trend.length > 0,
        initial: trailingWindow(full, RANGE_DAYS['3M']),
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

    const [cursor, setCursor] = useState<{
        from: number;
        index: number;
    } | null>(null);

    const visible = useMemo(() => trend.slice(from, to), [trend, from, to]);
    const endsToday = to >= trend.length;

    const deloadIndices = useMemo(() => {
        const deload = new Set(annotations.deload);
        const indices: number[] = [];
        visible.forEach((point, index) => {
            if (deload.has(point.date)) indices.push(index);
        });
        return indices;
    }, [visible, annotations]);

    const labels = useMemo(
        () => visible.map((p) => formatNaiveMonthDayId(p.date)),
        [visible],
    );

    const data = useMemo(
        () => ({
            labels,
            datasets: [
                {
                    label: 'long-term load',
                    data: visible.map((p) => p.ctl),
                    borderColor: GROUND.line,
                    backgroundColor: `${PALETTE.horizon}22`,
                    borderWidth: 3,
                    pointRadius: visible.map((_, index) =>
                        endsToday && index === visible.length - 1 ? 5 : 0,
                    ),
                    pointBackgroundColor: GROUND.line,
                    pointBorderColor: GROUND.pointBorder,
                    pointBorderWidth: 2,
                    tension: 0.25,
                    fill: 'start',
                    clip: 8,
                },
            ],
        }),
        [visible, labels, endsToday],
    );

    const options = useMemo(
        () => ({
            responsive: true,
            maintainAspectRatio: false,
            animation: reducedMotion
                ? (false as const)
                : { duration: 900, easing: 'easeOutQuart' as const },
            layout: { padding: { right: 8 } },
            interaction: { mode: 'index' as const, intersect: false },
            onHover: (
                _event: ChartEvent,
                elements: ActiveElement[],
                chart: Chart,
            ): void => {
                plotRef.current = {
                    left: chart.chartArea.left,
                    right: chart.chartArea.right,
                };
                const overlay = overlayOf(chart);
                const index = elements[0]?.index ?? null;
                if (!overlay || overlay.cursorIndex === index) return;
                overlay.cursorIndex = index;
                chart.draw();
                setCursor(index === null ? null : { from, index });
            },
            plugins: {
                legend: { display: false },
                tooltip: { enabled: false },
                fitnessOverlay: {
                    deloadIndices,
                    deloadColor: PALETTE.stone,
                    cursorIndex: null,
                    cursorColor: GROUND.border,
                },
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: {
                        color: GROUND.tick,
                        font: { size: 11 },
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 4,
                    },
                    border: { display: false },
                },
                y: { display: false, grace: '10%' },
            },
        }),
        [reducedMotion, deloadIndices, from],
    );

    const latest = trend.at(-1);
    if (latest === undefined) {
        return (
            <EffortHero
                tone="rest"
                gauge={false}
                voice={voice}
                action={
                    <div className="flex flex-col gap-4">
                        <p className="type-body">
                            not enough training history yet to draw a trend.
                        </p>
                        {action}
                    </div>
                }
            />
        );
    }

    const activePoint =
        cursor !== null && cursor.from === from ? visible[cursor.index] : null;

    return (
        <EffortHero
            tone="rest"
            gauge={
                <div data-theme="dark">
                    <div className="flex items-center justify-between gap-2">
                        <div className="type-label min-w-0">
                            {activePoint ? (
                                `${formatNaiveMonthDayId(activePoint.date)} · load ${Math.round(activePoint.ctl)}`
                            ) : (
                                <>
                                    long-term load{' '}
                                    <MetricExplainer
                                        metricKey="ctl"
                                        size="xs"
                                    />
                                </>
                            )}
                        </div>
                        <ChartRangeChips
                            ranges={['1M', '3M']}
                            allLabel="1Y"
                            full={full}
                            window={zoom.window}
                            onChange={zoom.show}
                        />
                    </div>
                    <div
                        ref={chartRef}
                        role="img"
                        aria-label={`Long-term load over ${visible.length} days, now at ${Math.round(latest.ctl)}.`}
                        className="mt-3 h-[10.5rem]"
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
                </div>
            }
            figure={String(Math.round(latest.ctl))}
            facts={loadFacts(trend, latest.ctl, visible[0])}
            voice={voice}
            action={action}
        />
    );
}

import type { ActiveElement, Chart, ChartEvent, Plugin } from 'chart.js';

import {
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent as ReactKeyboardEvent,
    type ReactNode,
} from 'react';

import ChartRangeChips from '@/components/collection/ChartRangeChips';
import DeferredLine from '@/components/collection/DeferredLine';
import EffortHero from '@/components/temari/EffortHero';
import { useChartZoom } from '@/hooks/useChartZoom';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { CHART_GROUND, PALETTE } from '@/lib/chartTokens';
import { formatDurationHMS, formatNaiveMonthDayId } from '@/lib/pace';
import { raceDistanceLabel } from '@/lib/raceGoal';

const MIN_SPAN_DAYS = 7;

/** The hero block is dark on both grounds, so its chart is too. */
const GROUND = CHART_GROUND.dark;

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

export interface StepLabel {
    index: number;
    text: string;
}

/** The supported time on the first day and on each day whose source effort changed it. */
export function stepLabels(
    points: ReadonlyArray<SupportedHistoryPoint>,
): StepLabel[] {
    return points.flatMap((point, index) =>
        index === 0 ||
        (point.new_source &&
            point.supported_time_sec !== points[index - 1]?.supported_time_sec)
            ? [{ index, text: formatDurationHMS(point.supported_time_sec) }]
            : [],
    );
}

/** "3:15 faster since aug 3", "… slower since …", or "no change since …". */
export function changeLine(
    points: ReadonlyArray<SupportedHistoryPoint>,
): string {
    const first = points[0];
    const latest = points.at(-1);
    if (first === undefined || latest === undefined) {
        return '';
    }
    const since = `since ${formatNaiveMonthDayId(first.date)}`;
    const gain = first.supported_time_sec - latest.supported_time_sec;
    if (gain === 0) {
        return `no change ${since}`;
    }

    return `${formatDurationHMS(Math.abs(gain))} ${gain > 0 ? 'faster' : 'slower'} ${since}`;
}

/** "1:45 to your target", or how far past it the supported time already is. */
export function targetLine(supportedSec: number, targetSec: number): string {
    const gap = supportedSec - targetSec;
    if (gap === 0) {
        return 'right on your target';
    }

    return gap > 0
        ? `${formatDurationHMS(gap)} to your target`
        : `${formatDurationHMS(-gap)} faster than your target`;
}

/** Whether there is a race and enough of its season to lead the page with. */
export function hasSupportedSeason(
    history: SupportedHistory | null | undefined,
): history is SupportedHistory {
    return (history?.points.length ?? 0) >= 2;
}

interface SupportedLabelsOptions {
    steps: StepLabel[];
    stepColor: string;
    targetText: string;
    targetColor: string;
    /** The visible index the scrub cursor sits on, or null. */
    cursorIndex: number | null;
    cursorColor: string;
}

function labelsOf(chart: Chart): SupportedLabelsOptions | undefined {
    return (
        chart.options.plugins as { supportedLabels?: SupportedLabelsOptions }
    ).supportedLabels;
}

const LABEL_HEIGHT = 12;
const LABEL_GAP = 6;

/**
 * Draws "your target m:ss" over the dashed target and each step's time above
 * its point, or below and to the right where it would cross the target, then
 * the scrub cursor: a dashed line and a dot on the picked day. The latest step
 * wins where two labels would touch, and the target's label drops under its
 * line where a step's time holds the place over it.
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
        ctx.font = `600 11px ${family}`;
        ctx.textAlign = 'left';
        const targetLeft = chartArea.left + 2;
        const targetRight =
            targetLeft + ctx.measureText(labels.targetText).width;
        let targetBelow = false;

        ctx.fillStyle = labels.stepColor;
        let nextLeft = Infinity;
        for (const step of labels.steps.toReversed()) {
            const value = supported[step.index];
            if (value === undefined) continue;
            const x = xScale.getPixelForValue(step.index);
            const y = yScale.getPixelForValue(value);
            const width = ctx.measureText(step.text).width;
            const above = y - 4;
            const crossesTarget =
                targetY > above - LABEL_HEIGHT - 2 && targetY < above + 2;

            const half = width / 2;
            const left = crossesTarget
                ? x + 4 + width > chartArea.right
                    ? x - 4 - width
                    : x + 4
                : Math.min(
                      Math.max(x - half, chartArea.left),
                      chartArea.right - width,
                  );
            if (left + width + LABEL_GAP > nextLeft) continue;
            nextLeft = left;
            targetBelow ||=
                !crossesTarget &&
                left < targetRight + LABEL_GAP &&
                Math.abs(targetY - 3 - above) < LABEL_HEIGHT;

            ctx.textBaseline = crossesTarget ? 'top' : 'bottom';
            ctx.fillText(step.text, left, crossesTarget ? y + 4 : above);
        }

        ctx.fillStyle = labels.targetColor;
        ctx.textBaseline = targetBelow ? 'top' : 'bottom';
        ctx.fillText(
            labels.targetText,
            targetLeft,
            targetBelow ? targetY + 3 : targetY - 3,
        );
        ctx.restore();

        const cursor =
            labels.cursorIndex === null
                ? undefined
                : supported[labels.cursorIndex];
        if (labels.cursorIndex === null || cursor === undefined) return;
        const cursorX = xScale.getPixelForValue(labels.cursorIndex);
        ctx.save();
        ctx.strokeStyle = labels.cursorColor;
        ctx.lineWidth = 1;
        ctx.setLineDash([2, 2]);
        ctx.beginPath();
        ctx.moveTo(cursorX, chartArea.top);
        ctx.lineTo(cursorX, chartArea.bottom);
        ctx.stroke();
        ctx.setLineDash([]);
        ctx.fillStyle = labels.stepColor;
        ctx.beginPath();
        ctx.arc(cursorX, yScale.getPixelForValue(cursor), 4, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
    },
};

const CHART_PLUGINS = [supportedLabelsPlugin];

/**
 * Trends' hero while a race has a season to show: the time recent runs support
 * now, its change since the season began and the gap to the target, under a
 * stepped line where faster is up.
 */
export default function SupportedPanel({
    history,
    distanceM,
    voice,
    action,
}: Readonly<{
    history: SupportedHistory;
    distanceM: number;
    /** Temari's line, under the figure. */
    voice?: ReactNode;
    action?: ReactNode;
}>) {
    const now = history.points.at(-1)!.supported_time_sec;

    return (
        <EffortHero
            tone="rest"
            gauge={
                <div data-theme="dark">
                    <SupportedChart
                        history={history}
                        distanceM={distanceM}
                        now={now}
                    />
                </div>
            }
            figure={formatDurationHMS(now)}
            longFacts
            facts={[
                changeLine(history.points),
                targetLine(now, history.target_time_sec),
            ]}
            voice={voice}
            action={action}
        />
    );
}

/** 1M/3M/all chips, pinch and ctrl + wheel zoom the season (see useChartZoom). */
function SupportedChart({
    history,
    distanceM,
    now,
}: Readonly<{ history: SupportedHistory; distanceM: number; now: number }>) {
    const reducedMotion = useReducedMotion();
    const { points, target_time_sec: target } = history;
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
        enabled: true,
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
    const endsToday = to >= points.length;
    const tipRef = useRef<HTMLDivElement>(null);
    const hoverEventRef = useRef<ChartEvent | null>(null);
    const [picked, setPicked] = useState<number | null>(null);
    const cursorIndex =
        picked !== null && picked >= from && picked < to ? picked - from : null;
    const { isPinching } = zoom;

    const data = useMemo(
        () => ({
            labels: visible.map((p) => formatNaiveMonthDayId(p.date)),
            datasets: [
                {
                    label: 'supported',
                    data: visible.map((p) => p.supported_time_sec),
                    borderColor: GROUND.line,
                    backgroundColor: `${PALETTE.horizon}22`,
                    borderWidth: 3,
                    pointRadius: visible.map((_, index) =>
                        endsToday && index === visible.length - 1 ? 5 : 0,
                    ),
                    pointBackgroundColor: GROUND.line,
                    pointBorderColor: GROUND.pointBorder,
                    pointBorderWidth: 2,
                    stepped: true,
                    fill: 'start',
                    clip: 8,
                },
                {
                    label: 'your target',
                    data: visible.map(() => target),
                    borderColor: GROUND.secondaryLine,
                    borderDash: [4, 4],
                    borderWidth: 1.5,
                    pointRadius: 0,
                    fill: false,
                },
            ],
        }),
        [visible, target, endsToday],
    );

    const steps = useMemo(() => stepLabels(visible), [visible]);

    const options = useMemo(
        () => ({
            responsive: true,
            maintainAspectRatio: false,
            animation: reducedMotion
                ? (false as const)
                : { duration: 900, easing: 'easeOutQuart' as const },
            layout: { padding: { top: 16, right: 8 } },
            interaction: { mode: 'index' as const, intersect: false },
            onHover: (
                event: ChartEvent,
                elements: ActiveElement[],
                chart: Chart,
            ): void => {
                plotRef.current = {
                    left: chart.chartArea.left,
                    right: chart.chartArea.right,
                };
                // chart.update() replays the last pointer event, which would undo a keyboard pick.
                if (event === hoverEventRef.current) return;
                hoverEventRef.current = event;
                const index = isPinching() ? undefined : elements[0]?.index;
                setPicked(index === undefined ? null : from + index);
            },
            plugins: {
                legend: { display: false },
                tooltip: { enabled: false },
                supportedLabels: {
                    steps,
                    stepColor: PALETTE.cream,
                    targetText: `your target ${formatDurationHMS(target)}`,
                    targetColor: PALETTE.cream,
                    cursorIndex,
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
                y: { display: false, reverse: true, grace: '10%' },
            },
        }),
        [reducedMotion, steps, target, cursorIndex, from, isPinching],
    );

    useEffect(() => {
        function close(event: MouseEvent) {
            if (!chartRef.current?.contains(event.target as Node)) {
                setPicked(null);
            }
        }
        document.addEventListener('click', close);
        return () => document.removeEventListener('click', close);
    }, []);

    useLayoutEffect(() => {
        const tip = tipRef.current;
        const box = chartRef.current;
        if (cursorIndex === null || !tip || !box) {
            return;
        }
        const width = box.getBoundingClientRect().width;
        const plot = plotRef.current ?? { left: 0, right: width };
        const x =
            plot.left +
            (cursorIndex / Math.max(visible.length - 1, 1)) *
                (plot.right - plot.left);
        const half = tip.offsetWidth / 2;
        tip.style.left = `${Math.min(Math.max(x, half + 4), width - half - 4)}px`;
    }, [cursorIndex, visible.length]);

    const pickedPoint = picked === null ? undefined : points[picked];
    const pickedText =
        pickedPoint === undefined
            ? null
            : {
                  date: formatNaiveMonthDayId(pickedPoint.date),
                  time: formatDurationHMS(pickedPoint.supported_time_sec),
                  source:
                      pickedPoint.source === null
                          ? null
                          : {
                                distance: raceDistanceLabel(
                                    pickedPoint.source.distance_m,
                                ),
                                date: formatNaiveMonthDayId(
                                    pickedPoint.source.date,
                                ),
                            },
              };

    function handleKeyDown(event: ReactKeyboardEvent<HTMLDivElement>) {
        if (zoom.handleKey(event, picked ?? undefined)) {
            return;
        }
        if (event.key === 'Escape') {
            setPicked(null);
            return;
        }
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }
        event.preventDefault();
        const base = picked ?? points.length - 1;
        const next = Math.min(
            Math.max(event.key === 'ArrowLeft' ? base - 1 : base + 1, 0),
            points.length - 1,
        );
        setPicked(next);
        // The day at the window's start is not drawn, so a day off the left edge needs the one before it revealed.
        zoom.reveal(next < from ? next - 1 : next);
    }

    return (
        <div>
            <div className="flex items-center justify-between gap-2">
                <p className="type-label min-w-0">
                    {raceDistanceLabel(distanceM)} your runs support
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
                tabIndex={0}
                role="slider"
                aria-label={`supported time over ${visible.length} days, now ${formatDurationHMS(now)}, against your target of ${formatDurationHMS(target)}. hover, drag or use the arrow keys to read a day; pinch, ctrl + scroll or plus and minus to zoom.`}
                aria-valuemin={0}
                aria-valuemax={points.length - 1}
                aria-valuenow={picked ?? points.length - 1}
                aria-valuetext={
                    pickedText === null
                        ? undefined
                        : `${pickedText.date}: ${pickedText.time}${pickedText.source === null ? '' : `, resting on the ${pickedText.source.distance} of ${pickedText.source.date}`}`
                }
                onKeyDown={handleKeyDown}
                className="focus-ring-on-sky relative mt-3 h-[10.5rem]"
                style={{ touchAction: 'pan-y' }}
                data-no-pull-refresh
            >
                <DeferredLine
                    data={data}
                    options={options}
                    plugins={CHART_PLUGINS}
                    updateMode="none"
                />
                {cursorIndex !== null && pickedText !== null && (
                    <div
                        ref={tipRef}
                        data-chart-tip
                        className="pointer-events-none absolute top-0 -translate-x-1/2 rounded-sm bg-cream px-2 py-1 text-meta font-bold whitespace-nowrap text-sky shadow-e2"
                    >
                        {`${pickedText.date} · ${pickedText.time}${pickedText.source === null ? '' : ` · ${pickedText.source.distance}, ${pickedText.source.date}`}`}
                    </div>
                )}
            </div>
        </div>
    );
}

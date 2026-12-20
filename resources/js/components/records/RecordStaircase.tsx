import { Link } from '@inertiajs/react';
import {
    useEffect,
    useId,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent as ReactKeyboardEvent,
    type PointerEvent as ReactPointerEvent,
} from 'react';

import type { ZoomWindow } from '@/lib/chartZoom';

import ChartRangeChips from '@/components/collection/ChartRangeChips';
import { useChartZoom } from '@/hooks/useChartZoom';
import { formatShortDateId } from '@/lib/pace';
import { formatRecord, type RecordKind } from '@/lib/records';

const VIEW_W = 320;
const VIEW_H = 160;
const PAD_X = 6;
const PAD_Y = 14;
const DAY_MS = 86_400_000;
const MIN_SPAN_DAYS = 14;

export interface RecordStep {
    value_sec: number;
    set_at: string;
    activity_id: number | null;
    gain_sec: number | null;
}

export interface FormWeek {
    week: string;
    date: string;
    value_sec: number;
    activity_id: number;
}

interface Datum {
    key: string;
    day: number;
    activityId: number | null;
    date: string;
    valueSec: number;
    record: boolean;
}

interface Point extends Datum {
    x: number;
    y: number;
}

interface Series {
    data: Datum[];
    steps: Datum[];
    full: ZoomWindow;
}

function dayOf(iso: string): number {
    return Date.parse(iso.slice(0, 10)) / DAY_MS;
}

function isoOf(day: number): string {
    return new Date(Math.round(day) * DAY_MS).toISOString().slice(0, 10);
}

/**
 * Records and weekly bests in date order, on a day axis from the first record
 * to today. A week's best that is itself a record run is the record, not a
 * second point.
 */
function buildSeries(
    steps: ReadonlyArray<RecordStep>,
    form: ReadonlyArray<FormWeek>,
    today: string,
): Series | null {
    const first = steps[0];
    if (first === undefined) {
        return null;
    }

    const startDay = dayOf(first.set_at);
    const stepData = steps.map((step) => ({
        key: `step-${step.set_at}-${step.value_sec}`,
        day: dayOf(step.set_at),
        activityId: step.activity_id,
        date: step.set_at,
        valueSec: step.value_sec,
        record: true,
    }));
    const recordRuns = new Set(steps.map((step) => step.activity_id));
    const data = [
        ...stepData,
        ...form
            .filter((week) => !recordRuns.has(week.activity_id))
            .map((week) => ({
                key: `form-${week.week}`,
                day: Math.max(dayOf(week.date), startDay),
                activityId: week.activity_id,
                date: week.date,
                valueSec: week.value_sec,
                record: false,
            })),
    ].sort((a, b) => a.day - b.day);

    return {
        data,
        steps: stepData,
        full: { start: startDay, end: Math.max(dayOf(today), startDay + 1) },
    };
}

/**
 * Projects the series into the viewBox for one zoom window. The y range fits
 * what is visible: the points inside the window, the record in force where it
 * opens, and the goal.
 */
function project(series: Series, view: ZoomWindow, goalSec: number | null) {
    const inView = series.data.filter(
        (datum) => datum.day >= view.start && datum.day <= view.end,
    );
    const inForce =
        series.steps.findLast((step) => step.day <= view.start) ??
        series.steps[0];
    const values = [
        ...inView.map((datum) => datum.valueSec),
        ...(inForce === undefined ? [] : [inForce.valueSec]),
        ...(goalSec === null ? [] : [goalSec]),
    ];
    const slowest = Math.max(...values);
    const span = slowest - Math.min(...values) || 1;

    const x = (day: number) =>
        ((day - view.start) / (view.end - view.start)) * VIEW_W;
    const y = (valueSec: number) =>
        PAD_Y + ((slowest - valueSec) / span) * (VIEW_H - PAD_Y * 2);

    const [first, ...rest] = series.steps;
    let path =
        first === undefined ? '' : `M${x(first.day)},${y(first.valueSec)}`;
    rest.forEach((step) => {
        path += ` H${x(step.day)} V${y(step.valueSec)}`;
    });
    path += ` H${x(series.full.end)}`;

    return {
        points: inView.map((datum) => ({
            ...datum,
            x: x(datum.day),
            y: y(datum.valueSec),
        })),
        path,
        goal: goalSec === null ? null : { valueSec: goalSec, y: y(goalSec) },
    };
}

/**
 * How a record came down: a step line that drops at every run that set it,
 * from the first record to today, with the recent weeks' bests as faint dots
 * and the race goal as a dashed line. Faster sits lower, so the line steps
 * down.
 *
 * A tap, drag (touch) or hover (mouse) picks the nearest marker or dot and
 * shows its tooltip, whose "open run" link is the way into the run; arrow
 * keys move between them in date order. The link ignores the click of a
 * press that began on the chart, since the tooltip can open under the
 * finger. `touch-pan-y` keeps vertical page scroll working on mobile.
 *
 * The range chips, two fingers, ctrl + wheel and +/- zoom the dates (see
 * useChartZoom), and the y range refits to what is in view.
 */
export default function RecordStaircase({
    steps,
    form,
    goalSec,
    kind,
    today,
}: Readonly<{
    steps: ReadonlyArray<RecordStep>;
    form: ReadonlyArray<FormWeek>;
    goalSec: number | null;
    kind: RecordKind;
    today: string;
}>) {
    const chartRef = useRef<HTMLDivElement>(null);
    const tipRef = useRef<HTMLDivElement>(null);
    const draggingRef = useRef(false);
    const pressedTipRef = useRef(false);
    const clipId = useId();
    const [pickedKey, setPickedKey] = useState<string | null>(null);

    const series = useMemo(
        () => buildSeries(steps, form, today),
        [steps, form, today],
    );
    const full = series?.full ?? { start: 0, end: 1 };
    const zoom = useChartZoom({
        target: chartRef,
        full,
        minSpan: MIN_SPAN_DAYS,
        rememberKey: 'zoom:record',
        enabled: series !== null,
        xFraction: (clientX) => {
            const rect = chartRef.current?.getBoundingClientRect();
            const width = rect?.width || VIEW_W + PAD_X * 2;
            return (
                ((clientX - (rect?.left ?? 0)) / width) *
                    ((VIEW_W + PAD_X * 2) / VIEW_W) -
                PAD_X / VIEW_W
            );
        },
    });

    const chart = useMemo(
        () => (series === null ? null : project(series, zoom.window, goalSec)),
        [series, zoom.window, goalSec],
    );
    const data = series?.data ?? [];
    const points = chart?.points ?? [];
    const pickedIndex = data.findIndex((datum) => datum.key === pickedKey);
    const picked = pickedIndex === -1 ? null : data[pickedIndex];
    const selected = points.find((point) => point.key === pickedKey) ?? null;

    useEffect(() => {
        function close(event: MouseEvent) {
            if (!chartRef.current?.contains(event.target as Node)) {
                setPickedKey(null);
            }
        }
        document.addEventListener('click', close);
        return () => document.removeEventListener('click', close);
    }, []);

    useLayoutEffect(() => {
        if (!selected || !tipRef.current || !chartRef.current) {
            return;
        }
        const halfTip = tipRef.current.offsetWidth / 2;
        const width = chartWidth(chartRef.current);
        const rawX = ((selected.x + PAD_X) / (VIEW_W + PAD_X * 2)) * width;
        tipRef.current.style.left = `${Math.min(
            Math.max(rawX, halfTip + 4),
            width - halfTip - 4,
        )}px`;
    }, [selected]);

    if (series === null || chart === null) {
        return null;
    }

    function nearestKey(clientX: number, clientY: number): string | null {
        const rect = chartRef.current?.getBoundingClientRect();
        const width = chartRef.current ? chartWidth(chartRef.current) : 0;
        const pointerX = clientX - (rect?.left ?? 0);
        const pointerY = clientY - (rect?.top ?? 0);

        let closest: string | null = null;
        let closestDistance = Infinity;
        points.forEach((point) => {
            const distance = Math.hypot(
                ((point.x + PAD_X) / (VIEW_W + PAD_X * 2)) * width - pointerX,
                point.y - pointerY,
            );
            if (distance < closestDistance) {
                closestDistance = distance;
                closest = point.key;
            }
        });
        return closest;
    }

    function onTip(event: ReactPointerEvent): boolean {
        return tipRef.current?.contains(event.target as Node) ?? false;
    }

    function handlePointerDown(event: ReactPointerEvent<HTMLDivElement>) {
        // A second finger is a pinch, even when it lands on the tooltip.
        if (zoom.isPinching()) {
            pressedTipRef.current = false;
            draggingRef.current = false;
            setPickedKey(null);
            return;
        }
        pressedTipRef.current = onTip(event);
        // Pointer capture retargets the click that follows, which would
        // swallow a tap on the tooltip's run link.
        if (pressedTipRef.current) {
            return;
        }
        event.currentTarget.setPointerCapture?.(event.pointerId);
        draggingRef.current = true;
        setPickedKey(nearestKey(event.clientX, event.clientY));
    }

    function handlePointerMove(event: ReactPointerEvent<HTMLDivElement>) {
        if (
            zoom.isPinching() ||
            (event.pointerType !== 'mouse' && !draggingRef.current) ||
            onTip(event)
        ) {
            return;
        }
        setPickedKey(nearestKey(event.clientX, event.clientY));
    }

    function endDrag() {
        draggingRef.current = false;
    }

    function handleKeyDown(event: ReactKeyboardEvent<HTMLDivElement>) {
        if (zoom.handleKey(event, picked?.day)) {
            return;
        }
        if (event.key === 'Escape') {
            setPickedKey(null);
            return;
        }
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }
        event.preventDefault();
        const base = pickedIndex === -1 ? data.length - 1 : pickedIndex;
        const next =
            data[
                Math.min(
                    Math.max(
                        event.key === 'ArrowLeft' ? base - 1 : base + 1,
                        0,
                    ),
                    data.length - 1,
                )
            ];
        if (next !== undefined) {
            setPickedKey(next.key);
            zoom.reveal(next.day);
        }
    }

    const { goal, path } = chart;

    return (
        <figure>
            <div className="mb-2 flex justify-end">
                <ChartRangeChips
                    ranges={['3M', '6M', '1Y']}
                    full={full}
                    window={zoom.window}
                    onChange={zoom.show}
                />
            </div>
            <div
                ref={chartRef}
                className="focus-ring relative touch-pan-y"
                data-no-pull-refresh
                tabIndex={0}
                role="slider"
                aria-label="how the record came down. drag, hover or use the arrow keys to move between runs; pinch, ctrl + scroll or plus and minus to zoom."
                aria-valuemin={0}
                aria-valuemax={data.length - 1}
                aria-valuenow={
                    pickedIndex === -1 ? data.length - 1 : pickedIndex
                }
                aria-valuetext={
                    picked
                        ? `${formatShortDateId(picked.date)}: ${formatRecord(picked.valueSec, kind)}, ${picked.record ? 'personal record' : 'best that week'}`
                        : undefined
                }
                onPointerDown={handlePointerDown}
                onPointerMove={handlePointerMove}
                onPointerUp={endDrag}
                onPointerCancel={endDrag}
                onKeyDown={handleKeyDown}
            >
                <svg
                    viewBox={`${-PAD_X} 0 ${VIEW_W + PAD_X * 2} ${VIEW_H}`}
                    width="100%"
                    height={VIEW_H}
                    preserveAspectRatio="none"
                    aria-hidden
                    className="overflow-visible"
                >
                    <defs>
                        <clipPath id={clipId}>
                            <rect
                                x={-PAD_X}
                                y={-PAD_Y}
                                width={VIEW_W + PAD_X * 2}
                                height={VIEW_H + PAD_Y * 2}
                            />
                        </clipPath>
                    </defs>
                    {goal !== null && (
                        <line
                            x1="0"
                            x2={VIEW_W}
                            y1={goal.y}
                            y2={goal.y}
                            stroke="var(--color-text-3)"
                            strokeWidth="1"
                            strokeDasharray="4 4"
                            vectorEffect="non-scaling-stroke"
                        />
                    )}
                    {selected && (
                        <line
                            x1={selected.x}
                            x2={selected.x}
                            y1="0"
                            y2={VIEW_H}
                            stroke="var(--color-border-strong)"
                            strokeWidth="1"
                            strokeDasharray="2 2"
                            vectorEffect="non-scaling-stroke"
                        />
                    )}
                    <g clipPath={`url(#${clipId})`}>
                        {points
                            .filter((point) => !point.record)
                            .map((point) => (
                                <Dot
                                    key={point.key}
                                    point={point}
                                    color="var(--color-text-3)"
                                    diameter={point === selected ? 9 : 5}
                                    opacity={point === selected ? 1 : 0.45}
                                />
                            ))}
                        <path
                            d={path}
                            fill="none"
                            stroke="var(--color-horizon-ink)"
                            strokeWidth="2.5"
                            strokeLinejoin="round"
                            vectorEffect="non-scaling-stroke"
                        />
                        {points
                            .filter((point) => point.record)
                            .map((point) => (
                                <g key={point.key}>
                                    <Dot
                                        point={point}
                                        color="var(--color-horizon-ink)"
                                        diameter={11}
                                    />
                                    <Dot
                                        point={point}
                                        color="var(--color-horizon)"
                                        diameter={7}
                                    />
                                </g>
                            ))}
                    </g>
                </svg>
                {goal !== null && (
                    <span
                        className="pointer-events-none absolute left-0 -translate-y-[130%] font-mono text-xs tabular-nums text-text-3"
                        style={{ top: goal.y }}
                    >
                        goal {formatRecord(goal.valueSec, kind)}
                    </span>
                )}
                {selected && (
                    <div
                        ref={tipRef}
                        data-chart-tip
                        className="absolute -translate-x-1/2 -translate-y-[130%] rounded-sm bg-sky px-2 py-1 text-meta font-bold whitespace-nowrap text-cream shadow-e2"
                        style={{ top: selected.y }}
                    >
                        <span>{`${formatShortDateId(selected.date)}${selected.record ? ' · PR' : ''} · ${formatRecord(selected.valueSec, kind)}`}</span>
                        {selected.activityId !== null && (
                            <Link
                                href={`/activities/${selected.activityId}`}
                                onClick={(event) => {
                                    if (
                                        event.detail > 0 &&
                                        !pressedTipRef.current
                                    ) {
                                        event.preventDefault();
                                    }
                                }}
                                className="focus-ring-on-sky hit-area ml-1 underline active:opacity-70"
                            >
                                open run →
                            </Link>
                        )}
                    </div>
                )}
            </div>
            <figcaption className="mt-2 flex justify-between font-mono text-xs tabular-nums text-text-3">
                <span>{formatShortDateId(isoOf(zoom.window.start))}</span>
                <span>
                    {zoom.window.end >= full.end
                        ? 'today'
                        : formatShortDateId(isoOf(zoom.window.end))}
                </span>
            </figcaption>
        </figure>
    );
}

function chartWidth(element: HTMLElement): number {
    return element.getBoundingClientRect().width || VIEW_W + PAD_X * 2;
}

function Dot({
    point,
    color,
    diameter,
    opacity = 1,
}: Readonly<{
    point: Point;
    color: string;
    diameter: number;
    opacity?: number;
}>) {
    return (
        <line
            x1={point.x}
            y1={point.y}
            x2={point.x}
            y2={point.y}
            stroke={color}
            strokeOpacity={opacity}
            strokeWidth={diameter}
            strokeLinecap="round"
            vectorEffect="non-scaling-stroke"
        />
    );
}

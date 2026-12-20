import { Link } from '@inertiajs/react';
import {
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent as ReactKeyboardEvent,
    type PointerEvent as ReactPointerEvent,
} from 'react';

import { formatShortDateId } from '@/lib/pace';
import { formatRecord, type RecordKind } from '@/lib/records';

const VIEW_W = 320;
const VIEW_H = 160;
const PAD_X = 6;
const PAD_Y = 14;
const DAY_MS = 86_400_000;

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

interface Point {
    key: string;
    x: number;
    y: number;
    activityId: number | null;
    date: string;
    valueSec: number;
    record: boolean;
}

interface Chart {
    points: Point[];
    path: string;
    start: string;
    goal: { valueSec: number; y: number } | null;
}

function dayOf(iso: string): number {
    return Date.parse(iso.slice(0, 10)) / DAY_MS;
}

/**
 * Records and weekly bests in date order, projected into the viewBox. A
 * week's best that is itself a record run is the record, not a second point.
 */
function buildChart(
    steps: ReadonlyArray<RecordStep>,
    form: ReadonlyArray<FormWeek>,
    goalSec: number | null,
    today: string,
): Chart | null {
    const first = steps[0];
    if (first === undefined) {
        return null;
    }

    const startDay = dayOf(first.set_at);
    const endDay = Math.max(dayOf(today), startDay + 1);
    const values = [
        ...steps.map((step) => step.value_sec),
        ...form.map((week) => week.value_sec),
        ...(goalSec === null ? [] : [goalSec]),
    ];
    const slowest = Math.max(...values);
    const span = slowest - Math.min(...values) || 1;

    const x = (iso: string) =>
        ((Math.max(dayOf(iso), startDay) - startDay) / (endDay - startDay)) *
        VIEW_W;
    const y = (valueSec: number) =>
        PAD_Y + ((slowest - valueSec) / span) * (VIEW_H - PAD_Y * 2);

    let path = `M0,${y(first.value_sec)}`;
    steps.slice(1).forEach((step) => {
        path += ` H${x(step.set_at)} V${y(step.value_sec)}`;
    });
    path += ` H${VIEW_W}`;

    const recordRuns = new Set(steps.map((step) => step.activity_id));
    const points: Point[] = [
        ...steps.map((step) => ({
            key: `step-${step.set_at}-${step.value_sec}`,
            x: x(step.set_at),
            y: y(step.value_sec),
            activityId: step.activity_id,
            date: step.set_at,
            valueSec: step.value_sec,
            record: true,
        })),
        ...form
            .filter((week) => !recordRuns.has(week.activity_id))
            .map((week) => ({
                key: `form-${week.week}`,
                x: x(week.date),
                y: y(week.value_sec),
                activityId: week.activity_id,
                date: week.date,
                valueSec: week.value_sec,
                record: false,
            })),
    ].sort((a, b) => a.x - b.x);

    return {
        points,
        path,
        start: first.set_at,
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
    const [pickedIndex, setPickedIndex] = useState<number | null>(null);

    const chart = useMemo(
        () => buildChart(steps, form, goalSec, today),
        [steps, form, goalSec, today],
    );
    const points = chart?.points ?? [];
    const selectedIndex =
        pickedIndex !== null && pickedIndex < points.length
            ? pickedIndex
            : null;
    const selected = selectedIndex === null ? null : points[selectedIndex];

    useEffect(() => {
        function close(event: MouseEvent) {
            if (!chartRef.current?.contains(event.target as Node)) {
                setPickedIndex(null);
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

    if (chart === null) {
        return null;
    }

    function nearestIndex(clientX: number, clientY: number): number {
        const rect = chartRef.current?.getBoundingClientRect();
        const width = chartRef.current ? chartWidth(chartRef.current) : 0;
        const pointerX = clientX - (rect?.left ?? 0);
        const pointerY = clientY - (rect?.top ?? 0);

        let closest = 0;
        let closestDistance = Infinity;
        points.forEach((point, index) => {
            const distance = Math.hypot(
                ((point.x + PAD_X) / (VIEW_W + PAD_X * 2)) * width - pointerX,
                point.y - pointerY,
            );
            if (distance < closestDistance) {
                closestDistance = distance;
                closest = index;
            }
        });
        return closest;
    }

    function onTip(event: ReactPointerEvent): boolean {
        return tipRef.current?.contains(event.target as Node) ?? false;
    }

    function handlePointerDown(event: ReactPointerEvent<HTMLDivElement>) {
        pressedTipRef.current = onTip(event);
        // Pointer capture retargets the click that follows, which would
        // swallow a tap on the tooltip's run link.
        if (pressedTipRef.current) {
            return;
        }
        event.currentTarget.setPointerCapture?.(event.pointerId);
        draggingRef.current = true;
        setPickedIndex(nearestIndex(event.clientX, event.clientY));
    }

    function handlePointerMove(event: ReactPointerEvent<HTMLDivElement>) {
        if (
            (event.pointerType !== 'mouse' && !draggingRef.current) ||
            onTip(event)
        ) {
            return;
        }
        setPickedIndex(nearestIndex(event.clientX, event.clientY));
    }

    function endDrag() {
        draggingRef.current = false;
    }

    function handleKeyDown(event: ReactKeyboardEvent<HTMLDivElement>) {
        if (event.key === 'Escape') {
            setPickedIndex(null);
            return;
        }
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }
        event.preventDefault();
        const base = selectedIndex ?? points.length - 1;
        const next = event.key === 'ArrowLeft' ? base - 1 : base + 1;
        setPickedIndex(Math.min(Math.max(next, 0), points.length - 1));
    }

    const { goal, path, start } = chart;

    return (
        <figure>
            <div
                ref={chartRef}
                className="focus-ring relative touch-pan-y"
                data-no-pull-refresh
                tabIndex={0}
                role="slider"
                aria-label="how the record came down. drag, hover or use the arrow keys to move between runs."
                aria-valuemin={0}
                aria-valuemax={points.length - 1}
                aria-valuenow={selectedIndex ?? points.length - 1}
                aria-valuetext={
                    selected
                        ? `${formatShortDateId(selected.date)}: ${formatRecord(selected.valueSec, kind)}, ${selected.record ? 'personal record' : 'best that week'}`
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
                <span>{formatShortDateId(start)}</span>
                <span>today</span>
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

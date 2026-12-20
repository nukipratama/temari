import { Link } from '@inertiajs/react';

import { cn } from '@/lib/cn';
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
    label: string;
    record: boolean;
}

function dayOf(iso: string): number {
    return Date.parse(iso.slice(0, 10)) / DAY_MS;
}

/**
 * How a record came down: a step line that drops at every run that set it,
 * from the first record to today, with the recent weeks' bests as faint dots
 * and the race goal as a dashed line. Faster sits lower, so the line steps
 * down. Every marker and dot opens the run behind it.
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

    const formPoints: Point[] = form.map((week) => ({
        key: `form-${week.week}`,
        x: x(week.date),
        y: y(week.value_sec),
        activityId: week.activity_id,
        record: false,
        label: `week of ${formatShortDateId(week.week)}, best ${formatRecord(week.value_sec, kind)}`,
    }));
    const stepPoints: Point[] = steps.map((step) => ({
        key: `step-${step.set_at}-${step.value_sec}`,
        x: x(step.set_at),
        y: y(step.value_sec),
        activityId: step.activity_id,
        record: true,
        label: `record ${formatRecord(step.value_sec, kind)}, ${formatShortDateId(step.set_at)}`,
    }));

    return (
        <figure className="relative">
            <svg
                viewBox={`${-PAD_X} 0 ${VIEW_W + PAD_X * 2} ${VIEW_H}`}
                width="100%"
                height={VIEW_H}
                preserveAspectRatio="none"
                aria-hidden
                className="overflow-visible"
            >
                {goalSec !== null && (
                    <line
                        x1="0"
                        x2={VIEW_W}
                        y1={y(goalSec)}
                        y2={y(goalSec)}
                        stroke="var(--color-text-3)"
                        strokeWidth="1"
                        strokeDasharray="4 4"
                        vectorEffect="non-scaling-stroke"
                    />
                )}
                {formPoints.map((point) => (
                    <Dot
                        key={point.key}
                        point={point}
                        color="var(--color-text-3)"
                        diameter={5}
                        opacity={0.45}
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
                {stepPoints.map((point) => (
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
            {[...formPoints, ...stepPoints]
                .sort((a, b) => a.x - b.x)
                .map((point) =>
                    point.activityId === null ? null : (
                        <Link
                            key={point.key}
                            href={`/activities/${point.activityId}`}
                            aria-label={point.label}
                            className={cn(
                                'focus-ring absolute size-11 -translate-x-1/2 -translate-y-1/2 rounded-full',
                                point.record && 'z-10',
                            )}
                            style={{
                                left: `${((point.x + PAD_X) / (VIEW_W + PAD_X * 2)) * 100}%`,
                                top: point.y,
                            }}
                        />
                    ),
                )}
            {goalSec !== null && (
                <span
                    className="pointer-events-none absolute left-0 -translate-y-[130%] font-mono text-xs tabular-nums text-text-3"
                    style={{ top: y(goalSec) }}
                >
                    goal {formatRecord(goalSec, kind)}
                </span>
            )}
            <figcaption className="mt-2 flex justify-between font-mono text-xs tabular-nums text-text-3">
                <span>{formatShortDateId(first.set_at)}</span>
                <span>today</span>
            </figcaption>
        </figure>
    );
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

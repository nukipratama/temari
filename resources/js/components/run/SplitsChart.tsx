import { Star } from 'lucide-react';
import { useId, useLayoutEffect, useRef, useState } from 'react';

import type {
    HardSecondsKm,
    RunHardMinutes,
    StreamSummaryPartial,
    StreamSummaryPerKm,
} from '@/types/inertia';

import FoldToggle from '@/components/temari/FoldToggle';
import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { formatHardMinutes } from '@/lib/hardMinutes';
import { lazyIsland } from '@/lib/lazyIsland';
import { formatKm } from '@/lib/pace';
import { computeBarWidth, paceScale, paceSecOf } from '@/lib/splits';

const CHART_HEIGHT = 104;
const HR_HEIGHT = 44;
/** Padding inside the HR strip so the polyline never touches its edges. */
const HR_TRACK_TOP = 4;
/** Past this many bars the axis counts in fives. */
const EVERY_KM_TICKS = 12;
const CROWDED_BARS = 21;

interface SplitTip {
    key: string;
    x: number;
    pace: string;
    hr: number | null;
    cadence: number | null;
}

interface Bar {
    key: string;
    /** Axis tick under the bar. */
    tick: string;
    pace: string | null;
    hr: number | null;
    cadence: number | null;
    fastest: boolean;
    /** The trailing sub-km remainder, drawn dashed and outside the ranking. */
    partial: boolean;
    cost: HardSecondsKm | null;
}

/** A pace printed above every bar only where the column is wide enough to hold them all. */
function paceLabelClass(bars: number): string {
    if (bars <= 8) {
        return 'block';
    }
    if (bars <= 10) {
        return 'hidden @min-[22rem]:block';
    }

    return bars <= CROWDED_BARS ? 'hidden @min-[40rem]:block' : 'hidden';
}

const HardMinuteHeatLine = lazyIsland(
    () => import('@/components/run/HardMinuteHeatLine'),
);

const HIGH_HR_EASY_PACE_FILL =
    'bg-leaf/40 bg-[repeating-linear-gradient(135deg,var(--color-stone)_0_2px,transparent_2px_6px)]';

function LegendSwatch({
    fill,
    children,
}: Readonly<{ fill: string; children: string }>) {
    return (
        <span className="type-label flex items-center gap-1.5 text-text-2">
            <i aria-hidden className={cn('size-2.5 rounded-full', fill)} />
            {children}
        </span>
    );
}

/** A km's bar, stacked easy → high HR at easy pace → hard from the ground up. */
function CostFill({ cost }: Readonly<{ cost: HardSecondsKm }>) {
    const total =
        cost.easy_sec + cost.high_hr_easy_pace_sec + cost.hard_sec || 1;
    const segments = [
        { key: 'hard', sec: cost.hard_sec, fill: 'bg-ember' },
        {
            key: 'high-hr-easy-pace',
            sec: cost.high_hr_easy_pace_sec,
            fill: HIGH_HR_EASY_PACE_FILL,
        },
        { key: 'easy', sec: cost.easy_sec, fill: 'bg-leaf' },
    ];

    return segments.map(
        (segment) =>
            segment.sec > 0 && (
                <span
                    key={segment.key}
                    className={cn('block w-full', segment.fill)}
                    style={{ height: `${(segment.sec / total) * 100}%` }}
                />
            ),
    );
}

/**
 * The km splits as bars, taller for a faster km, with its pace above it. A run
 * whose hard minutes are known colors each bar by what its seconds cost. A tap
 * on a bar reads that km out; `read more` opens the heart rate under the bars,
 * the color key and the heat behind a high heart rate.
 */
export default function SplitsChart({
    rows,
    partial,
    hardMinutes = null,
    feelsLikeC = null,
    dewPointC = null,
}: Readonly<{
    rows: StreamSummaryPerKm[];
    partial?: StreamSummaryPartial | null;
    hardMinutes?: RunHardMinutes | null;
    feelsLikeC?: number | null;
    dewPointC?: number | null;
}>) {
    const chartRef = useRef<HTMLDivElement>(null);
    const tipRef = useRef<HTMLDivElement>(null);
    const [tip, setTip] = useState<SplitTip | null>(null);
    const [open, setOpen] = useState(false);
    const detailsId = useId();

    useLayoutEffect(() => {
        if (!tip || !tipRef.current || !chartRef.current) return;
        const chartWidth = chartRef.current.clientWidth;
        const halfTipWidth = tipRef.current.offsetWidth / 2;
        tipRef.current.style.left = `${Math.min(
            Math.max(tip.x, halfTipWidth + 4),
            chartWidth - halfTipWidth - 4,
        )}px`;
    }, [tip]);

    const { fastest, slowest } = paceScale(rows);
    const fastestRow =
        fastest != null
            ? (rows.find((r) => paceSecOf(r) === fastest) ?? null)
            : null;

    const costByKm = new Map(
        (hardMinutes?.per_km ?? []).map((cost) => [cost.km, cost]),
    );
    const costed = costByKm.size > 0;

    const bars: Bar[] = rows.map((row, i) => ({
        key: row.km != null ? `km-${row.km}` : `row-${i}`,
        tick: `${row.km ?? '?'}`,
        pace: row.pace ?? null,
        hr: row.avg_hr ?? null,
        cadence: row.avg_cadence_spm ?? null,
        fastest: row === fastestRow,
        partial: false,
        cost: costByKm.get(row.km) ?? null,
    }));
    if (partial) {
        bars.push({
            key: 'partial',
            tick: formatKm(partial.distance_m, 1),
            pace: partial.pace ?? null,
            hr: partial.avg_hr ?? null,
            cadence: partial.avg_cadence_spm ?? null,
            fastest: false,
            partial: true,
            cost: null,
        });
    }

    // Reuses the splits bar scale rather than a raw min→max stretch: a run whose
    // kms are all within a second or two must read as consistent, not as a
    // dramatic swing (see computeBarWidth's FULL_SPREAD_SEC band).
    const barHeight = (bar: Bar): number =>
        (computeBarWidth(
            bar.pace != null ? paceSecOf({ pace: bar.pace }) : null,
            fastest,
            slowest,
        ) /
            100) *
        CHART_HEIGHT;

    function selectBar(
        event: React.MouseEvent<HTMLButtonElement>,
        bar: Bar,
    ): void {
        if (!chartRef.current || bar.pace === null) return;
        const chartRect = chartRef.current.getBoundingClientRect();
        const barRect = event.currentTarget.getBoundingClientRect();
        setTip((prev) =>
            prev?.key === bar.key
                ? null
                : {
                      key: bar.key,
                      pace: bar.pace as string,
                      hr: bar.hr,
                      cadence: bar.cadence,
                      x: barRect.left + barRect.width / 2 - chartRect.left,
                  },
        );
    }

    const crowded = bars.length > CROWDED_BARS;
    const labelClass = paceLabelClass(bars.length);

    return (
        <section className="@container">
            <div className="mb-3 flex flex-wrap items-baseline justify-between gap-x-3">
                <h2 className="type-title">splits</h2>
                {hardMinutes && (
                    <p
                        className={cn(
                            'type-label',
                            hardMinutes.minutes > 0
                                ? 'text-ember-ink'
                                : 'text-text-2',
                        )}
                    >
                        {formatHardMinutes(hardMinutes.minutes)} hard min
                    </p>
                )}
            </div>

            <div ref={chartRef} className="relative">
                {tip && (
                    <div
                        ref={tipRef}
                        role="status"
                        className="absolute z-10 -translate-x-1/2 -translate-y-full whitespace-nowrap rounded-sm bg-ink px-2.5 py-1.5 text-center shadow-e2"
                        style={{ top: -8, left: tip.x }}
                    >
                        <div className="text-xs font-bold tabular-nums text-cream">
                            {tip.pace}/km
                        </div>
                        <div className="mt-0.5 text-xs tabular-nums text-cream/80">
                            ♡ {tip.hr ?? '—'} · {tip.cadence ?? '—'} spm
                        </div>
                        <span
                            aria-hidden
                            className="absolute left-1/2 top-full -translate-x-1/2 border-[5px] border-transparent border-t-ink"
                        />
                    </div>
                )}
                <div className={cn('flex', crowded ? 'gap-0.5' : 'gap-1')}>
                    {bars.map((bar) => (
                        <button
                            key={bar.key}
                            id={
                                bar.partial
                                    ? undefined
                                    : `anchor-split-${bar.tick}`
                            }
                            type="button"
                            onClick={(event) => selectBar(event, bar)}
                            aria-label={`Km ${bar.tick}, ${bar.pace ?? 'no'} pace`}
                            className="pressable focus-ring flex min-w-0 flex-1 flex-col items-center justify-end gap-1 rounded-sm"
                        >
                            {bar.fastest && (
                                <Icon
                                    icon={Star}
                                    width={12}
                                    height={12}
                                    aria-hidden
                                    className="flex-none fill-current text-icon-accent"
                                />
                            )}
                            <span
                                aria-hidden
                                className={cn(
                                    'type-label whitespace-nowrap text-foreground',
                                    labelClass,
                                )}
                            >
                                {bar.pace}
                            </span>
                            <div
                                className={cn(
                                    'flex w-full flex-col overflow-hidden rounded-sm transition-opacity',
                                    bar.partial
                                        ? 'border border-dashed border-border-strong'
                                        : bar.cost
                                          ? null
                                          : bar.fastest && !costed
                                            ? 'bg-horizon'
                                            : 'bg-muted',
                                    tip && tip.key !== bar.key && 'opacity-40',
                                )}
                                style={{ height: barHeight(bar) }}
                            >
                                {bar.cost && <CostFill cost={bar.cost} />}
                            </div>
                            <span className="type-label h-[1.35em] whitespace-nowrap text-text-2">
                                {(bars.length <= EVERY_KM_TICKS ||
                                    Number(bar.tick) % 5 === 0) &&
                                    bar.tick}
                            </span>
                        </button>
                    ))}
                </div>
            </div>

            <FoldToggle
                expanded={open}
                onClick={() => setOpen((was) => !was)}
                controls={detailsId}
                className="hit-area mt-2"
            />
            <div id={detailsId}>
                {open && (
                    <>
                        <HrTrace bars={bars} />
                        <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span className="type-label text-text-2">
                                taller is faster
                            </span>
                            {costed && (
                                <>
                                    <LegendSwatch fill="bg-leaf">
                                        easy
                                    </LegendSwatch>
                                    <LegendSwatch fill={HIGH_HR_EASY_PACE_FILL}>
                                        high HR, easy pace
                                    </LegendSwatch>
                                    <LegendSwatch fill="bg-ember">
                                        hard
                                    </LegendSwatch>
                                </>
                            )}
                        </div>
                        {fastestRow?.pace != null && (
                            <p className="type-body mt-3 font-bold">
                                km {fastestRow.km} was fastest,{' '}
                                {fastestRow.pace}/km
                                {fastestRow.avg_hr != null &&
                                    ` at ${fastestRow.avg_hr} bpm`}
                            </p>
                        )}
                        {hardMinutes && (
                            <HardMinuteHeatLine
                                hardMinutes={hardMinutes}
                                feelsLikeC={feelsLikeC}
                                dewPointC={dewPointC}
                            />
                        )}
                    </>
                )}
            </div>
        </section>
    );
}

/**
 * Heart rate km by km, on its own strip under the bars it lines up with. Drawn
 * only when at least two bars carry a reading: one point is not a line.
 */
function HrTrace({ bars }: Readonly<{ bars: Bar[] }>) {
    const present = bars
        .map((bar) => bar.hr)
        .filter((hr): hr is number => hr != null);
    if (present.length < 2) {
        return null;
    }

    const min = Math.min(...present);
    const max = Math.max(...present);
    const span = max - min || 1;
    const band = HR_HEIGHT - HR_TRACK_TOP * 2;
    const points = bars
        .map((bar, i) =>
            bar.hr == null
                ? null
                : `${((i + 0.5) / bars.length) * 100},${
                      HR_TRACK_TOP + ((max - bar.hr) / span) * band
                  }`,
        )
        .filter((p): p is string => p !== null)
        .join(' ');

    return (
        <div className="mt-3">
            <p className="type-label text-text-2">
                heart rate, {min === max ? min : `${min} to ${max}`} bpm
            </p>
            <svg
                viewBox={`0 0 100 ${HR_HEIGHT}`}
                preserveAspectRatio="none"
                aria-hidden
                className="mt-1 w-full"
                style={{ height: HR_HEIGHT }}
            >
                <polyline
                    points={points}
                    fill="none"
                    stroke="var(--color-foreground)"
                    strokeWidth="2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    vectorEffect="non-scaling-stroke"
                />
            </svg>
        </div>
    );
}

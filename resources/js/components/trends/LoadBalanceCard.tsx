import type {
    FitnessChartAnnotations,
    FitnessTrendPoint,
} from '@/components/trends/panels/FitnessPanel';
import type {
    TrainingLoad,
    WeekComparison as WeekComparisonPayload,
} from '@/types/inertia';

import MetricExplainer from '@/components/MetricExplainer';
import {
    belowPeakLine,
    LoadChart,
} from '@/components/trends/panels/FitnessPanel';
import { Card } from '@/components/ui/card';
import FoldCard from '@/components/ui/FoldCard';
import StatTile from '@/components/ui/StatTile';
import { PALETTE } from '@/lib/chartTokens';
import {
    formatSignedForm,
    formStatusMeaning,
    formStatusWord,
    type LoadBalance,
    loadBalanceOf,
} from '@/lib/formStatus';
import { ID_MONTH_SHORT, formatShortDateId } from '@/lib/pace';

const BAND_DAYS = 90;
const DAY_MS = 86_400_000;

function warmUpLine(knownFrom: string, asOf: string): string {
    const daysToGo = Math.max(
        1,
        Math.round((Date.parse(knownFrom) - Date.parse(asOf)) / DAY_MS),
    );

    return `still learning your load · ${daysToGo} ${daysToGo === 1 ? 'day' : 'days'} to go`;
}

type BandBucket = LoadBalance | 'learning';

const BAND_COLOR: Record<BandBucket, string> = {
    fresh: PALETTE.leaf,
    steady: PALETTE.stone,
    heavy: PALETTE.ember,
    learning: PALETTE.line,
};

const BAND_LABEL: Record<BandBucket, string> = {
    fresh: 'fresh',
    steady: 'steady',
    heavy: 'heavy',
    learning: 'still learning your load',
};

interface BandRun {
    bucket: BandBucket;
    length: number;
    /** The run's first date — a stable, real key, unlike its array index. */
    startDate: string;
}

/** Collapses the per-day form-status band into contiguous runs, so the strip
 *  is a handful of flex segments rather than one per day. */
function bandRuns(trend: ReadonlyArray<FitnessTrendPoint>): BandRun[] {
    const runs: BandRun[] = [];
    for (const point of trend) {
        const bucket =
            point.form_status === null
                ? 'learning'
                : loadBalanceOf(point.form_status);
        const last = runs[runs.length - 1];
        if (last && last.bucket === bucket) {
            last.length += 1;
        } else {
            runs.push({ bucket, length: 1, startDate: point.date });
        }
    }
    return runs;
}

/** Plain-primary-label + jargon-behind-a-ⓘ for the three side-by-side cost
 *  tiles (voice-and-tone's jargon-accessibility tier). */
function TileLabel({
    plain,
    metricKey,
}: Readonly<{ plain: string; metricKey: 'trimp' | 'monotony' | 'strain' }>) {
    return (
        <>
            {plain}
            <MetricExplainer metricKey={metricKey} size="xs" />
        </>
    );
}

type WeeklyRange = { low: number; high: number } | null;

/** "steady for you: 400 to 500.": the athlete's own normal range, when
 *  there's enough history to size one. */
function trimpMeaning(weeklyTrimp: number | null, range: WeeklyRange): string {
    if (weeklyTrimp === null || range === null) {
        return 'heart rate and time, added up over your last 7 days.';
    }

    return `steady for you: ${range.low} to ${range.high}.`;
}

/** Same shape as {@link trimpMeaning}, for how varied the week was. */
function monotonyMeaning(monotony: number | null, range: WeeklyRange): string {
    if (monotony === null) {
        return "how varied your training's been. every run at the same effort pushes this up, so mix in an easy day to bring it down.";
    }

    if (range === null) {
        return "how varied your training's been over your last 7 days.";
    }

    return `steady for you: ${range.low.toFixed(1)} to ${range.high.toFixed(1)}.`;
}

/** Same shape as {@link trimpMeaning}, for the week's total cost. */
function strainMeaning(strain: number | null, range: WeeklyRange): string {
    if (strain === null) {
        return "the week's effort multiplied by how varied it was, the total cost you're carrying.";
    }

    if (range === null) {
        return "the week's effort multiplied by how varied it was, over your last 7 days.";
    }

    return `steady for you: ${range.low} to ${range.high}.`;
}

function dateParts(iso: string): {
    day: number;
    month: string | undefined;
    year: string | undefined;
} {
    const [year, month, day] = iso.split('-');

    return { day: Number(day), month: ID_MONTH_SHORT[Number(month) - 1], year };
}

function dateRangeLabel(
    range: WeekComparisonPayload['date_ranges']['load'],
): string {
    if (range.start === range.end) return formatShortDateId(range.end);

    const start = dateParts(range.start);
    const end = dateParts(range.end);

    if (start.year !== end.year)
        return `${formatShortDateId(range.start)}–${formatShortDateId(range.end)}`;
    if (start.month === end.month)
        return `${start.day}–${end.day} ${end.month} ${end.year}`;

    return `${start.day} ${start.month}–${end.day} ${end.month} ${end.year}`;
}

/** The load balance strip: each day's state over the last three months, as colored runs with their names. */
function LoadBand({
    trend,
}: Readonly<{ trend: ReadonlyArray<FitnessTrendPoint> }>) {
    const runs = bandRuns(trend.slice(-BAND_DAYS));
    const buckets = Array.from(new Set(runs.map((run) => run.bucket)));

    if (runs.length === 0) {
        return null;
    }

    return (
        <div>
            <p className="type-label text-text-2">your last 3 months</p>
            <div
                className="mt-2 flex h-2.5 gap-px overflow-hidden rounded-full"
                aria-hidden
            >
                {runs.map((run) => (
                    <span
                        key={run.startDate}
                        style={{
                            flexGrow: run.length,
                            backgroundColor: BAND_COLOR[run.bucket],
                            opacity: run.bucket === 'steady' ? 0.35 : 0.7,
                        }}
                    />
                ))}
            </div>
            <ul className="type-label mt-2 flex flex-wrap gap-x-3 gap-y-1 text-text-2">
                {buckets.map((bucket) => (
                    <li
                        key={bucket}
                        className="inline-flex items-center gap-1.5"
                    >
                        <span
                            aria-hidden
                            className="size-2 rounded-full"
                            style={{ backgroundColor: BAND_COLOR[bucket] }}
                        />
                        {BAND_LABEL[bucket]}
                    </li>
                ))}
            </ul>
        </div>
    );
}

function balanceDetail(
    load: TrainingLoad,
    asOf: string,
    below: string | null,
): string {
    if (load.form_status === null) {
        return warmUpLine(load.form_known_from, asOf);
    }

    return below !== null && loadBalanceOf(load.form_status) === 'fresh'
        ? `${below}, with recent load lighter than your longer-term load.`
        : formStatusMeaning(load.form_status);
}

/**
 * What the last seven days cost: the load balance in one word, its numbers
 * behind a tap. With `withLongTerm` it also holds the long-term load and its
 * line, for a page whose hero shows something else.
 */
export default function LoadBalanceCard({
    load,
    window,
    trend,
    annotations,
    withLongTerm = false,
}: Readonly<{
    load: TrainingLoad | null;
    window: WeekComparisonPayload['date_ranges']['load'];
    trend: ReadonlyArray<FitnessTrendPoint>;
    annotations?: FitnessChartAnnotations;
    withLongTerm?: boolean;
}>) {
    const latest = withLongTerm ? trend.at(-1) : undefined;
    const name =
        latest === undefined
            ? 'load balance'
            : `training load ${Math.round(latest.ctl)}`;

    if (load === null) {
        return (
            <Card>
                <h2 className="type-title">load balance</h2>
                <p className="type-body mt-1 text-text-2">
                    not enough training history yet to read it.
                </p>
            </Card>
        );
    }

    return (
        <FoldCard
            title={`${name}: ${load.form_status === null ? 'learning' : formStatusWord(load.form_status)}`}
            detail={balanceDetail(
                load,
                window.end,
                latest === undefined ? null : belowPeakLine(trend),
            )}
        >
            <div className="flex flex-col gap-5">
                {latest !== undefined && (
                    <LoadChart trend={trend} annotations={annotations} />
                )}
                {load.form_status !== null && (
                    <p className="type-body">
                        <span className="font-bold">
                            {formatSignedForm(load.form)}
                        </span>{' '}
                        today: long-term load minus short-term load.
                    </p>
                )}
                <LoadBand trend={trend} />
                <div>
                    <p className="type-label mb-2 text-text-2">
                        last 7 days · {dateRangeLabel(window)}
                    </p>
                    <div className="grid grid-cols-2 gap-2 min-[360px]:grid-cols-3">
                        <StatTile
                            subgrid
                            label={<TileLabel plain="load" metricKey="trimp" />}
                            value={
                                load.weekly_trimp !== null
                                    ? String(Math.round(load.weekly_trimp))
                                    : '—'
                            }
                            sub={trimpMeaning(
                                load.weekly_trimp,
                                load.weekly_trimp_range,
                            )}
                        />
                        <StatTile
                            subgrid
                            label={
                                <TileLabel
                                    plain="sameness"
                                    metricKey="monotony"
                                />
                            }
                            value={
                                load.monotony !== null
                                    ? load.monotony.toFixed(1)
                                    : '—'
                            }
                            sub={monotonyMeaning(
                                load.monotony,
                                load.monotony_range,
                            )}
                        />
                        <StatTile
                            subgrid
                            label={
                                <TileLabel
                                    plain="total cost"
                                    metricKey="strain"
                                />
                            }
                            value={
                                load.strain !== null
                                    ? String(Math.round(load.strain))
                                    : '—'
                            }
                            sub={strainMeaning(load.strain, load.strain_range)}
                        />
                    </div>
                </div>
            </div>
        </FoldCard>
    );
}

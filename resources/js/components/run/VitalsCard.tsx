import {
    Flame,
    Footprints,
    Mountain,
    Route,
    Scale,
    TrendingUp,
} from 'lucide-react';

import type { ActivityDetail, StreamSummary } from '@/types/inertia';

import EmptyPanel from '@/components/ui/EmptyPanel';
import Eyebrow from '@/components/ui/Eyebrow';
import { type IconComponent } from '@/components/ui/Icon';
import StatTile from '@/components/ui/StatTile';
import { showsDecoupling, showsGrade } from '@/lib/anchors';
import { cn } from '@/lib/cn';
import { formatKm } from '@/lib/pace';
import { DECOUPLING_HIGH_PCT } from '@/types/generated';

/** The bar's span, wide enough to hold a resting and a maximal reading. */
const HR_SCALE_MIN = 100;
const HR_SCALE_MAX = 190;

function hrScalePct(bpm: number): number {
    const clamped = Math.min(Math.max(bpm, HR_SCALE_MIN), HR_SCALE_MAX);
    return ((clamped - HR_SCALE_MIN) / (HR_SCALE_MAX - HR_SCALE_MIN)) * 100;
}

/**
 * Where the decoupling marker sits on the leaf→citrus→ember gradient. 0% drift
 * is "held steady" at the green end; the scale runs to twice the high-drift
 * threshold, so a genuinely bad run pins the red end rather than falling off it.
 */
function decouplingPct(value: number): number {
    return (
        Math.min(Math.max(value, 0), DECOUPLING_HIGH_PCT * 2) *
        (100 / (DECOUPLING_HIGH_PCT * 2))
    );
}

function decouplingNote(
    decoupling: number,
    detail: ActivityDetail,
): { text: string; warn: boolean } {
    // A hot run drifts HR up for a physiological reason (body works harder to
    // shed heat), not a fitness regression, so it doesn't earn the warn tone.
    // Only applies to a positive drift, mirroring the backend's rule
    // (RuleBasedRunInsights decoupling > DecouplingBands::HIGH) — a large negative
    // decoupling isn't HR drift at all, so heat can't explain it away.
    const wasHot = detail.ran_hot === true && detail.weather_temp_c != null;
    const high = Math.abs(decoupling) > DECOUPLING_HIGH_PCT;

    if (decoupling > DECOUPLING_HIGH_PCT && wasHot) {
        return {
            text: `normal, it was ${Math.round(detail.weather_temp_c as number)}°C out`,
            warn: false,
        };
    }

    return {
        text: high
            ? 'breathing drifted in the second half'
            : 'breathing held steady to the end',
        warn: high,
    };
}

interface VitalTile {
    label: string;
    icon: IconComponent;
    value: string;
    /**
     * The `metric:<name>` this tile draws, so a claim about it can point here.
     * Null where the tile draws something the anchor namespace has no name for:
     * the cadence tile is an average, not `cadence_drop`, and pointing a claim
     * about the drop at the average would ground it in the wrong number.
     */
    metric: string | null;
}

/**
 * The run's readings: heart rate on a scale bar with its max marked, a tile for
 * each number the hero leaves out, then decoupling as a position on a leaf→ember
 * gradient. Anything the run did not record is simply absent.
 */
export default function VitalsCard({
    detail,
    summary,
}: Readonly<{
    detail: ActivityDetail;
    summary: StreamSummary;
}>) {
    const avgHr =
        detail.average_heartrate != null
            ? Math.round(detail.average_heartrate)
            : null;
    const maxHr = detail.max_heartrate ?? null;

    const tiles: VitalTile[] = [];
    if (detail.average_cadence != null) {
        tiles.push({
            label: 'spm',
            icon: Footprints,
            value: `${Math.round(detail.average_cadence * 2)}`,
            metric: null,
        });
    }
    // stream_summary is an untyped DB JSON blob; a corrupt or legacy row can
    // carry an unusable reading, which must not render as "NaN%". Only a run
    // that actually climbed shows a grade, so a flat GPS run doesn't show 0%.
    const maxGrade = Number(summary.max_grade_pct);
    if (showsGrade(summary)) {
        tiles.push({
            label: 'steepest grade',
            icon: Mountain,
            value: `${maxGrade}%`,
            metric: 'grade',
        });
        if (summary.gap_pace != null) {
            tiles.push({
                label: 'flat pace /km',
                icon: Scale,
                value: summary.gap_pace,
                metric: 'gap_pace',
            });
        }
    }

    const decoupling = showsDecoupling(summary)
        ? Number(summary.steady_effort_decoupling_pct)
        : null;

    if (detail.trimp_edwards != null) {
        tiles.push({
            label: 'trimp',
            icon: Flame,
            value: `${Math.round(detail.trimp_edwards)}`,
            metric: null,
        });
    }

    if (avgHr === null && tiles.length === 0 && decoupling === null) {
        return (
            <EmptyPanel
                as="section"
                title="technical detail hasn't been read yet."
            />
        );
    }

    if (detail.total_elevation_gain != null) {
        tiles.push({
            label: 'm up',
            icon: TrendingUp,
            value: `${Math.round(detail.total_elevation_gain)}`,
            metric: null,
        });
    }
    if (detail.distance != null) {
        tiles.push({
            label: 'km',
            icon: Route,
            value: formatKm(detail.distance, 2),
            metric: null,
        });
    }

    return (
        <section>
            {avgHr !== null && (
                <>
                    <Eyebrow
                        kind="caption"
                        token="micro"
                        tone="ink-3"
                        className="mb-1.5"
                    >
                        Heart rate
                    </Eyebrow>
                    <div className="flex items-end justify-between gap-3">
                        <div>
                            <b className="text-stat-sm font-bold tabular-nums tracking-[-0.02em] text-foreground">
                                {avgHr}
                            </b>
                            <span className="ml-1 text-label-micro text-text-2">
                                avg bpm
                            </span>
                        </div>
                        {maxHr !== null && (
                            <div>
                                <b className="text-base font-bold tabular-nums text-foreground">
                                    {maxHr}
                                </b>
                                <span className="ml-1 text-label-micro text-text-3">
                                    max
                                </span>
                            </div>
                        )}
                    </div>
                    <div className="relative mt-2.5 h-2 rounded-full bg-muted">
                        <div
                            className="h-full rounded-full bg-icon-accent"
                            style={{ width: `${hrScalePct(avgHr)}%` }}
                        />
                        {maxHr !== null && (
                            <div
                                aria-hidden
                                className="absolute top-1/2 h-3.5 w-0.5 -translate-y-1/2 rounded-full bg-foreground"
                                style={{ left: `${hrScalePct(maxHr)}%` }}
                            />
                        )}
                    </div>
                </>
            )}

            {tiles.length > 0 && (
                <div
                    className={cn(
                        'grid grid-cols-2 gap-2 min-[360px]:grid-cols-3',
                        avgHr !== null && 'mt-4',
                    )}
                >
                    {tiles.map((tile) => (
                        <StatTile
                            key={tile.label}
                            id={
                                tile.metric === null
                                    ? undefined
                                    : `anchor-metric-${tile.metric}`
                            }
                            icon={tile.icon}
                            label={tile.label}
                            value={tile.value}
                        />
                    ))}
                </div>
            )}

            {decoupling !== null && (
                <Decoupling value={decoupling} detail={detail} />
            )}
        </section>
    );
}

function Decoupling({
    value,
    detail,
}: Readonly<{ value: number; detail: ActivityDetail }>) {
    const note = decouplingNote(value, detail);

    return (
        <div id="anchor-metric-decoupling" className="mt-3.5">
            <div className="flex items-center justify-between gap-3">
                <Eyebrow kind="caption" token="micro" tone="ink-3" as="span">
                    Decoupling
                </Eyebrow>
                <b
                    className={cn(
                        'text-sm font-bold tabular-nums',
                        note.warn ? 'text-ember-ink' : 'text-icon-accent',
                    )}
                >
                    {value >= 0 ? '+' : ''}
                    {value.toFixed(1)}%
                </b>
            </div>
            <div className="relative mt-2 h-1.5 rounded-full bg-[linear-gradient(90deg,var(--color-leaf),var(--color-citrus),var(--color-ember))]">
                <div
                    aria-hidden
                    className="absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-card bg-foreground shadow-e1"
                    style={{ left: `${decouplingPct(value)}%` }}
                />
            </div>
            <p className="mt-2 font-sans text-xs text-text-2">{note.text}</p>
        </div>
    );
}

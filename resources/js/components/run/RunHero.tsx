import { MapPin, Share2 } from 'lucide-react';

import type { ActivityDetail, Mood } from '@/types/inertia';

import PrBibStamp, { type PrBib } from '@/components/run/PrBibStamp';
import RunRing from '@/components/run/RunRing';
import EffortHero from '@/components/temari/EffortHero';
import { Icon } from '@/components/ui/Icon';
import { splitLocationLines } from '@/lib/location';
import { MOOD_LABEL } from '@/lib/mood';
import { formatKm, formatPace, formatShortDateTimeId } from '@/lib/pace';

interface RunHeroProps {
    detail: ActivityDetail;
    mood: Mood;
    /** Elapsed time, pre-formatted H:MM:SS. */
    duration: string;
    paceSec: number | null;
    hr: number | null;
    /** The splits are still being fetched, so the ring has nothing to draw yet. */
    awaitingDetail?: boolean;
    /** Opens the share-card popup. Omitted when this run has no card to share. */
    onShare?: () => void;
    /** Non-null on every view of a run that holds a tracked record. */
    prBib?: PrBib | null;
}

/** The run in one look: its name, a ring of its kms around the route, where it happened, then distance, time, pace and heart rate. */
export default function RunHero({
    detail,
    mood,
    duration,
    paceSec,
    hr,
    awaitingDetail = false,
    onShare,
    prBib = null,
}: Readonly<RunHeroProps>) {
    const tone = detail.effort ?? 'unknown';

    return (
        <EffortHero
            tone={tone}
            heading={
                <header
                    data-run-morph={detail.activity_id}
                    className="hero-bar-row mb-3 grid min-h-11 grid-cols-[2.75rem_minmax(0,1fr)_2.75rem] items-start gap-2 text-center"
                >
                    <div className="col-start-2">
                        <h1 className="type-body font-bold text-balance break-words">
                            {detail.name ?? 'run'}
                        </h1>
                        <p className="type-label">
                            {formatShortDateTimeId(detail.start_date_local)} ·{' '}
                            {MOOD_LABEL[mood]}
                        </p>
                    </div>
                    {onShare && (
                        <button
                            type="button"
                            onClick={onShare}
                            aria-label="Share"
                            className="pressable focus-ring-on-sky -mr-1 inline-flex size-11 items-center justify-center rounded-full"
                        >
                            <Icon
                                icon={Share2}
                                width={20}
                                height={20}
                                aria-hidden
                            />
                        </button>
                    )}
                </header>
            }
            gauge={
                <>
                    <RunRing
                        tone={tone}
                        rows={detail.stream_summary?.per_km ?? []}
                        partial={detail.stream_summary?.partial_split ?? null}
                        polyline={detail.summary_polyline ?? null}
                        pose={mood}
                        waiting={awaitingDetail}
                        className="mx-auto"
                    />
                    {detail.location_name && (
                        <RunPlace location={detail.location_name} />
                    )}
                </>
            }
            figure={formatKm(detail.distance, 1)}
            unit="km"
            facts={[
                duration,
                ...(paceSec === null ? [] : [`${formatPace(paceSec)}/km`]),
                ...(hr === null ? [] : [`${hr} bpm`]),
            ]}
            action={prBib !== null && <PrBibStamp bib={prBib} />}
        />
    );
}

/** Where the run happened, as the caption of its route. */
function RunPlace({ location }: Readonly<{ location: string }>) {
    const [place, region] = splitLocationLines(location);

    return (
        <div
            data-run-place
            className="mt-3 text-center text-balance break-words"
        >
            <p className="type-body font-bold">
                <Icon
                    icon={MapPin}
                    width={14}
                    height={14}
                    aria-hidden
                    className="mr-1 inline align-[-0.125em]"
                />
                {place}
            </p>
            {region && <p className="type-label">{region}</p>}
        </div>
    );
}

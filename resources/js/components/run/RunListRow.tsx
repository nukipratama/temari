import { Link } from '@inertiajs/react';
import { MapPin } from 'lucide-react';
import { memo } from 'react';

import type { ActivityDetail } from '@/types/inertia';

import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { EFFORT_BLOCK_CLASS, EFFORT_ICON_CLASS } from '@/lib/effort';
import { placeName } from '@/lib/location';
import { formatKm, formatPace, paceSecPerKm } from '@/lib/pace';
import { weekdayLabel } from '@/lib/plan';
import { activityUrl } from '@/lib/routes';
import { morphRunCard } from '@/lib/runMorph';
import { EFFORT_WORD } from '@/pages/Activities/calendarBars';

/** One run in two lines: its day on its effort color, its name and km, then where it happened, how hard and how fast. */
function RunListRow({ detail }: Readonly<{ detail: ActivityDetail }>) {
    const paceSec = paceSecPerKm(detail.elapsed_time, detail.distance);
    const name = detail.name ?? 'run';
    const effort = detail.effort ?? 'unknown';
    const date = detail.start_date_local;

    return (
        <Link
            href={activityUrl(detail)}
            data-run-morph={detail.activity_id}
            viewTransition={morphRunCard(detail.activity_id)}
            data-effort-saved={detail.has_perceived_effort}
            className="pressable focus-ring -mx-2 flex items-center gap-3 rounded-md px-2 py-2.5 transition-colors hover:bg-muted"
        >
            <span
                data-effort={effort}
                className={cn(
                    'flex size-12 flex-none flex-col items-center justify-center rounded-md',
                    EFFORT_BLOCK_CLASS[effort],
                )}
            >
                {date === null ? (
                    '—'
                ) : (
                    <>
                        <span className="type-label leading-none lowercase">
                            {weekdayLabel(date)}
                        </span>{' '}
                        <span className="type-title leading-none">
                            {Number(date.slice(8, 10))}
                        </span>
                    </>
                )}
            </span>{' '}
            <span className="min-w-0 flex-1">
                <span className="flex items-baseline justify-between gap-3">
                    <span
                        title={name}
                        className="type-body min-w-0 truncate font-bold"
                    >
                        {name}
                    </span>{' '}
                    <span className="type-title flex-none whitespace-nowrap">
                        {formatKm(detail.distance, 1)}{' '}
                        <span className="type-label">km</span>
                    </span>
                </span>{' '}
                <span className="type-label mt-0.5 flex items-center justify-between gap-2 text-text-2">
                    {detail.location_name ? (
                        <span
                            data-run-place
                            title={detail.location_name}
                            className="inline-flex min-w-0 items-center gap-1 rounded-full bg-secondary px-2 py-0.5 font-bold text-foreground"
                        >
                            <Icon
                                icon={MapPin}
                                width={12}
                                height={12}
                                aria-hidden
                                className="flex-none text-icon-accent"
                            />
                            <span className="truncate">
                                {placeName(detail.location_name)}
                            </span>
                        </span>
                    ) : (
                        <span>no place</span>
                    )}{' '}
                    <span className="flex-none whitespace-nowrap">
                        <span
                            className={cn(
                                'font-bold',
                                EFFORT_ICON_CLASS[effort],
                            )}
                        >
                            {EFFORT_WORD[effort]}
                        </span>{' '}
                        {paceSec !== null && (
                            <span className="max-[359px]:hidden">
                                · {formatPace(paceSec)}/km
                            </span>
                        )}
                    </span>
                </span>
            </span>
        </Link>
    );
}

export default memo(RunListRow);

import type { PlanDay } from '@/lib/plan';

import { cn } from '@/lib/cn';
import { EFFORT_BAR_CLASS, sessionTypeEffort } from '@/lib/effort';
import { formatKm } from '@/lib/pace';
import { weekdayLabel } from '@/lib/plan';

/** What a bar is drawn from. */
export type DayCellDay = Pick<
    PlanDay,
    'date' | 'session_type' | 'distance_km' | 'prescribed_km' | 'actual_km'
>;

export const kmFigure = (km: number | null): string =>
    formatKm(km === null ? null : km * 1000, 1);

/** The borderless column both Today's and Plan's week bars wrap their day
 *  content in — only the ring/selection state differs between the two. */
export const DAY_CELL_CLASS =
    'focus-ring relative flex h-full flex-col items-center gap-1 rounded-sm px-0.5 pt-1.5 pb-2 transition-colors hover:bg-muted';

const plannedKm = (day: DayCellDay): number =>
    day.session_type === 'rest' ? 0 : (day.prescribed_km ?? day.distance_km);

/** The km a full-height bar stands for: the week's longest day, planned or run. */
export function weekBarScaleKm(days: ReadonlyArray<DayCellDay>): number {
    return Math.max(
        0,
        ...days.map((day) => Math.max(plannedKm(day), day.actual_km ?? 0)),
    );
}

function barHeight(km: number, scaleKm: number): string {
    return `${Math.max(12, (km / scaleKm) * 100)}%`;
}

/**
 * One day of the week bars on Today and Plan: the km above a bar as tall as the
 * day's distance against the week's longest, in the session's effort color, then
 * the weekday. What was run is solid and what is planned is faint, so only today
 * can show both; a past day that was not run is a hollow bar with no number. The
 * interactive wrapper (a `Link` on Today, a tab `button` on Plan) names the day
 * and its status in words and owns the ring.
 */
export function DayCellBody({
    day,
    today,
    scaleKm,
}: Readonly<{ day: DayCellDay; today: string; scaleKm: number }>) {
    const isPast = day.date < today;
    const planned = plannedKm(day);
    const ran = day.date <= today && day.actual_km !== 0 ? day.actual_km : null;
    const barKm = isPast ? (ran ?? planned) : Math.max(planned, ran ?? 0);
    const isMissed = isPast && ran === null;
    const fill = EFFORT_BAR_CLASS[sessionTypeEffort(day.session_type)];

    return (
        <>
            <span className="flex h-24 w-full flex-col items-center justify-end gap-1">
                {barKm === 0 ? (
                    <span
                        data-bar="rest"
                        className="h-1 w-full rounded-full bg-border"
                    />
                ) : (
                    <>
                        <span
                            className={cn(
                                'type-label',
                                ran === null
                                    ? 'text-text-2'
                                    : 'font-extrabold text-foreground',
                            )}
                        >
                            {isMissed ? '\u00a0' : kmFigure(ran ?? planned)}
                        </span>
                        <span className="flex min-h-0 w-full flex-1 items-end">
                            {isMissed ? (
                                <span
                                    data-bar="missed"
                                    className="w-full rounded-sm border-[1.5px] border-dashed border-text-3"
                                    style={{
                                        height: barHeight(barKm, scaleKm),
                                    }}
                                />
                            ) : (
                                <span
                                    data-bar="day"
                                    className="relative w-full overflow-hidden rounded-sm"
                                    style={{
                                        height: barHeight(barKm, scaleKm),
                                    }}
                                >
                                    <span
                                        className={cn(
                                            'absolute inset-0 opacity-38',
                                            fill,
                                        )}
                                    />
                                    {ran !== null && (
                                        <span
                                            data-bar="ran"
                                            className={cn(
                                                'absolute inset-x-0 bottom-0',
                                                fill,
                                            )}
                                            style={{
                                                height: `${(ran / barKm) * 100}%`,
                                            }}
                                        />
                                    )}
                                </span>
                            )}
                        </span>
                    </>
                )}
            </span>
            <span className="type-label text-text-2">
                {weekdayLabel(day.date)}
            </span>
        </>
    );
}

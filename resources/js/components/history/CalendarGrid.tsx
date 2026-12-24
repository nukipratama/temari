import { Link } from '@inertiajs/react';
import { ChevronDown, Info, Sparkle } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import type { WeeklySnapshotWithRecap } from '@/types/inertia';

import Chip from '@/components/ui/Chip';
import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { weekRangeLabel } from '@/lib/pace';
import { activityUrl } from '@/lib/routes';
import { RARITY_INK, RARITY_LABELS } from '@/lib/runcard';
import {
    barSegments,
    describeDay,
    EFFORT_FILL,
    gridMaxKm,
    hasRun,
    kmLabel,
    runCount,
} from '@/pages/Activities/calendarBars';
import {
    type CalendarCell,
    type WeekRow,
} from '@/pages/Activities/useCalendar';
import { runsLabel } from '@/pages/Activities/weekBuckets';

import RecapStory from './RecapStory';
import WeeklyStatLine, { weekFallback } from './WeeklyStatLine';

const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as const;
const COLS = 'grid grid-cols-7 gap-1';
const RELOAD_PROPS = ['weeklySnapshots'];

/**
 * The month as one small bar chart per week, under a row that names the week,
 * its km and its runs and opens its recap. Bar height is the day's distance
 * against the grid's longest day, bar color its effort.
 */
export default function CalendarGrid({
    weeks,
    snapshotsByWeek,
    onOpenKey,
    onOpenDay,
}: Readonly<{
    weeks: ReadonlyArray<WeekRow>;
    snapshotsByWeek: Map<string, WeeklySnapshotWithRecap>;
    onOpenKey: () => void;
    onOpenDay: (cell: CalendarCell) => void;
}>) {
    const [openWeek, setOpenWeek] = useState<string | null>(null);
    const maxKm = gridMaxKm(weeks.flatMap((week) => week.days));

    return (
        <div>
            <div className={COLS}>
                {WEEKDAYS.map((label) => (
                    <span
                        key={label}
                        className="type-label text-center text-text-2"
                    >
                        {label}
                    </span>
                ))}
            </div>
            <div className="divide-y divide-border">
                {weeks.map((week) => {
                    const snapshot =
                        snapshotsByWeek.get(week.weekEnding) ?? null;
                    const recapId = `week-${week.weekStart}-recap`;
                    const expanded = openWeek === week.weekStart;

                    return (
                        <div key={week.weekStart} className="pt-1 pb-2.5">
                            <WeekRowButton
                                week={week}
                                expanded={expanded}
                                recapId={snapshot === null ? null : recapId}
                                onToggle={() =>
                                    setOpenWeek(
                                        expanded ? null : week.weekStart,
                                    )
                                }
                            />
                            <div className={COLS}>
                                {week.days.map((day) => (
                                    <DayBar
                                        key={day.date}
                                        cell={day}
                                        maxKm={maxKm}
                                        onOpenDay={onOpenDay}
                                    />
                                ))}
                            </div>
                            {expanded && snapshot !== null && (
                                <WeekRecapPanel
                                    id={recapId}
                                    week={week}
                                    snapshot={snapshot}
                                />
                            )}
                        </div>
                    );
                })}
            </div>
            <button
                type="button"
                aria-haspopup="dialog"
                onClick={onOpenKey}
                className="type-label pressable focus-ring flex min-h-11 items-center gap-1.5 rounded-xs text-text-2 hover:text-foreground"
            >
                <Icon icon={Info} width={16} height={16} aria-hidden />
                effort key
            </button>
        </div>
    );
}

/** A week without a recap has nothing to open, so its row is plain text. */
function WeekRowButton({
    week,
    expanded,
    recapId,
    onToggle,
}: Readonly<{
    week: WeekRow;
    expanded: boolean;
    recapId: string | null;
    onToggle: () => void;
}>) {
    const runs = week.days.reduce((sum, day) => sum + runCount(day), 0);
    const className =
        'type-label flex min-h-11 w-full items-center justify-between gap-2 text-left';
    const content = (
        <>
            <span className="font-bold">{weekRangeLabel(week.weekStart)}</span>{' '}
            <span className="flex items-center gap-1 text-text-2">
                {kmLabel(week.totalKm)} km · {runsLabel(runs)}
                {recapId !== null && (
                    <Icon
                        icon={ChevronDown}
                        width={16}
                        height={16}
                        aria-hidden
                        className={cn(
                            'flex-none transition-transform motion-reduce:transition-none',
                            expanded && 'rotate-180',
                        )}
                    />
                )}
            </span>
        </>
    );

    if (recapId === null) {
        return <div className={className}>{content}</div>;
    }

    return (
        <button
            type="button"
            aria-expanded={expanded}
            aria-controls={expanded ? recapId : undefined}
            onClick={onToggle}
            className={cn(
                className,
                'pressable focus-ring rounded-xs hover:text-text-2',
            )}
        >
            {content}
        </button>
    );
}

function DayBar({
    cell,
    maxKm,
    onOpenDay,
}: Readonly<{
    cell: CalendarCell;
    maxKm: number;
    onOpenDay: (cell: CalendarCell) => void;
}>) {
    const ran = hasRun(cell);
    const segments = ran ? barSegments(cell, maxKm) : [];
    const heightPct = Math.min(
        100,
        segments.reduce((sum, segment) => sum + segment.heightPct, 0),
    );

    return (
        <DayTarget
            cell={cell}
            onOpenDay={onOpenDay}
            className={cn(
                'flex min-w-0 flex-col items-center rounded-sm transition-colors',
                ran && 'hover:bg-muted',
                !cell.is_current_month && 'opacity-35',
            )}
        >
            <span className="flex h-16 w-full flex-col items-center justify-end">
                {ran && (
                    <>
                        <span className="type-label font-extrabold whitespace-nowrap">
                            {kmLabel(cell.distance_km ?? 0)}
                        </span>
                        <span
                            className="flex w-full flex-col-reverse gap-[2px]"
                            style={{
                                height: `calc((100% - 1.25rem) * ${heightPct / 100})`,
                            }}
                        >
                            {segments.map((segment) => (
                                <span
                                    key={segment.activityId}
                                    aria-hidden
                                    className={cn(
                                        'w-full rounded-xs',
                                        EFFORT_FILL[segment.effort],
                                    )}
                                    style={{ flex: `${segment.heightPct} 1 0` }}
                                />
                            ))}
                        </span>
                    </>
                )}
                {!ran && (
                    <span
                        aria-hidden
                        className={cn(
                            'w-full',
                            cell.effort === 'rest'
                                ? EFFORT_FILL.rest
                                : 'h-1 rounded-full bg-border',
                        )}
                    />
                )}
            </span>
            <span
                className={cn(
                    'type-label mt-1 flex size-6 items-center justify-center rounded-full',
                    ran ? 'font-extrabold' : 'text-text-2',
                    cell.is_today && 'ring-[1.5px] ring-icon-accent',
                )}
            >
                {cell.day}
            </span>
        </DayTarget>
    );
}

/** A day with one run links to its detail, 2+ opens the sheet, empty is inert. */
function DayTarget({
    cell,
    onOpenDay,
    className,
    children,
}: Readonly<{
    cell: CalendarCell;
    onOpenDay: (cell: CalendarCell) => void;
    className?: string;
    children: ReactNode;
}>) {
    const n = runCount(cell);
    const label = describeDay(cell);
    const id = cell.activity_id ?? cell.runs[0]?.activity_id ?? null;

    if (n === 1 && id !== null) {
        return (
            <Link
                href={activityUrl({ activity_id: id })}
                aria-label={label}
                className={cn('pressable focus-ring', className)}
            >
                {children}
            </Link>
        );
    }
    if (n > 1) {
        return (
            <button
                type="button"
                aria-label={label}
                aria-haspopup="dialog"
                onClick={() => onOpenDay(cell)}
                className={cn('pressable focus-ring', className)}
            >
                {children}
            </button>
        );
    }
    return (
        <div aria-label={label} className={className}>
            {children}
        </div>
    );
}

function WeekRecapPanel({
    id,
    week,
    snapshot,
}: Readonly<{
    id: string;
    week: WeekRow;
    snapshot: WeeklySnapshotWithRecap;
}>) {
    return (
        <div id={id} className="mt-3">
            <RecapStory
                analysis={snapshot.recap_analysis}
                fallback={weekFallback(snapshot)}
                awaitingSchedule={snapshot.is_current_week}
                isChainHead={snapshot.is_chain_head}
                inertiaReloadProps={RELOAD_PROPS}
                stats={
                    <div className="flex flex-wrap items-start gap-2">
                        <WeeklyStatLine snapshot={snapshot} />
                        {week.rarity && (
                            <Chip className={RARITY_INK[week.rarity]}>
                                <Icon
                                    icon={Sparkle}
                                    width={10}
                                    height={10}
                                    aria-hidden
                                />
                                {RARITY_LABELS[week.rarity]} card
                            </Chip>
                        )}
                    </div>
                }
            />
        </div>
    );
}

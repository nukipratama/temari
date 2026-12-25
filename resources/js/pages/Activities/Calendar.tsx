import { Deferred, Head, Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';

import type { AnalysisPayload, WeeklySnapshotWithRecap } from '@/types/inertia';

import AiOutageBanner from '@/components/AiOutageBanner';
import CalendarGrid from '@/components/history/CalendarGrid';
import HistoryNav from '@/components/history/HistoryNav';
import {
    CalendarGridSkeleton,
    HeroFigureSkeleton,
    MonthRecapSkeleton,
} from '@/components/history/HistorySkeleton';
import RecapCard from '@/components/history/RecapCard';
import { rendersNothing } from '@/components/temari/AnalysisStatus';
import EffortHero from '@/components/temari/EffortHero';
import { Card } from '@/components/ui/card';
import { Icon, IconComponent } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import { appLayout } from '@/layouts/appLayout';
import { tapIsland } from '@/lib/lazyIsland';
import { consistencyOf } from '@/pages/Activities/calendarBars';

import { useCalendar, type CalendarCell } from './useCalendar';
import useMonthReload from './useMonthReload';
import { runsLabel, snapshotsByWeekEnding } from './weekBuckets';

/**
 * DayRunsSheet pulls in Base UI's Overlay/Sheet chunk (~15KB gzipped): keep
 * it off Calendar's static import closure, loading it only once a multi-run
 * day is actually opened. EffortLegend rides the same chunk.
 */
const DayRunsSheet = tapIsland(
    () => import('@/components/history/DayRunsSheet'),
);
const EffortLegend = tapIsland(
    () => import('@/components/history/EffortLegend'),
);

export { type CalendarCell } from './useCalendar';

/** The monthly recap payload plus the chain-head flag the controller adds. */
export type MonthlyRecap = AnalysisPayload & {
    is_chain_head: boolean;
};

interface CalendarProps {
    cells?: ReadonlyArray<CalendarCell>;
    month: string;
    monthLabel: string;
    prevMonth: string;
    /** Null on the month today is in. */
    nextMonth: string | null;
    todayMonth: string;
    weeklySnapshots?: ReadonlyArray<WeeklySnapshotWithRecap>;
    monthlyRecap?: MonthlyRecap;
}

/** Props reloaded on a month change, so the swipe/nav partial reload keeps the header in sync too. */
const MONTH_RELOAD_PROPS = [
    'month',
    'monthLabel',
    'prevMonth',
    'nextMonth',
    'cells',
    'weeklySnapshots',
    'monthlyRecap',
];

const NO_CELLS: ReadonlyArray<CalendarCell> = [];

const RECAP_RELOAD_PROPS = ['monthlyRecap'];

const calendarMonthUrl = (month: string): string =>
    `/history?view=calendar&month=${month}`;

export default function Calendar({
    cells,
    monthLabel,
    prevMonth,
    nextMonth,
    month,
    todayMonth,
    weeklySnapshots = [],
    monthlyRecap,
}: Readonly<CalendarProps>) {
    const { weeks, isCurrentMonth } = useCalendar({
        cells: cells ?? NO_CELLS,
        month,
        todayMonth,
    });
    const [openDay, setOpenDay] = useState<CalendarCell | null>(null);
    const [keyOpen, setKeyOpen] = useState(false);

    const snapshotsByWeek = useMemo(
        () => snapshotsByWeekEnding(weeklySnapshots),
        [weeklySnapshots],
    );
    const consistency = useMemo(
        () => consistencyOf(cells ?? NO_CELLS),
        [cells],
    );
    const reloading = useMonthReload(MONTH_RELOAD_PROPS);
    const waiting = reloading || cells === undefined;

    return (
        <>
            <Head title={`History · Calendar · ${monthLabel}`} />
            <div className="page-hero">
                <EffortHero
                    tone="unknown"
                    gauge={false}
                    heading={
                        <MonthNav
                            label={monthLabel.toLowerCase()}
                            prevMonth={prevMonth}
                            nextMonth={nextMonth}
                        />
                    }
                    {...(waiting
                        ? { action: <HeroFigureSkeleton /> }
                        : {
                              figure: String(Math.round(consistency.km)),
                              unit: 'km',
                              facts: [
                                  runsLabel(consistency.runs),
                                  `${consistency.ranDays} of ${consistency.daysInMonth} days`,
                                  `best streak ${consistency.longestStreak}`,
                              ],
                          })}
                />
            </div>
            <AiOutageBanner />
            <PageContainer>
                <HistoryNav active="calendar" />

                <div
                    key={month}
                    data-testid="calendar-month-area"
                    className="mt-4 flex flex-col gap-4"
                >
                    <MonthDeferred
                        reloading={reloading}
                        data={['monthlyRecap']}
                        fallback={<MonthRecapSkeleton />}
                    >
                        {() =>
                            monthlyRecap &&
                            hasStory(monthlyRecap, isCurrentMonth) && (
                                <RecapCard
                                    title="how the month went"
                                    analysis={monthlyRecap}
                                    isChainHead={monthlyRecap.is_chain_head}
                                    inertiaReloadProps={RECAP_RELOAD_PROPS}
                                />
                            )
                        }
                    </MonthDeferred>

                    <Card>
                        <MonthDeferred
                            reloading={reloading}
                            data={['cells', 'weeklySnapshots']}
                            fallback={<CalendarGridSkeleton />}
                        >
                            {() => (
                                <CalendarGrid
                                    weeks={weeks}
                                    snapshotsByWeek={snapshotsByWeek}
                                    onOpenKey={() => setKeyOpen(true)}
                                    onOpenDay={setOpenDay}
                                />
                            )}
                        </MonthDeferred>
                    </Card>
                </div>

                <EffortLegend
                    asked={keyOpen}
                    onDownloadFailed={() => setKeyOpen(false)}
                    open={keyOpen}
                    onOpenChange={setKeyOpen}
                />

                <DayRunsSheet
                    asked={openDay !== null}
                    onDownloadFailed={() => setOpenDay(null)}
                    cell={openDay}
                    onClose={() => setOpenDay(null)}
                />
            </PageContainer>
        </>
    );
}

/** The running month has no story until it closes. */
function hasStory(recap: MonthlyRecap, isCurrentMonth: boolean): boolean {
    return isCurrentMonth
        ? recap.status === 'done'
        : !rendersNothing(recap.status, recap.content);
}

function MonthDeferred({
    reloading,
    data,
    fallback,
    children,
}: Readonly<{
    reloading: boolean;
    data: string[];
    fallback: ReactNode;
    children: () => ReactNode;
}>) {
    return reloading ? (
        fallback
    ) : (
        <Deferred data={data} fallback={fallback}>
            {children}
        </Deferred>
    );
}

function MonthNav({
    label,
    prevMonth,
    nextMonth,
}: Readonly<{
    label: string;
    prevMonth: string;
    nextMonth: string | null;
}>) {
    return (
        <div className="-mx-3 -mt-2 flex items-center justify-between gap-2">
            <NavButton
                month={prevMonth}
                icon={ChevronLeft}
                label="previous month"
            />
            <h1 className="type-title text-center">{label}</h1>
            {nextMonth === null ? (
                <span aria-hidden="true" className="size-11 flex-none" />
            ) : (
                <NavButton
                    month={nextMonth}
                    icon={ChevronRight}
                    label="next month"
                />
            )}
        </div>
    );
}

function NavButton({
    month,
    icon,
    label,
}: Readonly<{ month: string; icon: IconComponent; label: string }>) {
    return (
        <Link
            href={calendarMonthUrl(month)}
            only={MONTH_RELOAD_PROPS}
            aria-label={label}
            preserveScroll
            className="pressable focus-ring-on-sky flex size-11 flex-none items-center justify-center rounded-full"
        >
            <Icon icon={icon} width={20} height={20} aria-hidden />
        </Link>
    );
}

Calendar.layout = appLayout;

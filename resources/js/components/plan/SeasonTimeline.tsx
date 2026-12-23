import { type ReactNode, useRef, useState } from 'react';

import type { NextWeekOutlook } from '@/components/plan/NextWeekCard';
import type {
    ForecastWeek,
    PlanDay,
    PlanWeek,
    SeasonSummaryWeek,
} from '@/lib/plan';
import type { PlanRaceCard, WeekSize } from '@/types/inertia';

import FoldRow from '@/components/plan/FoldRow';
import WeeksList from '@/components/plan/WeeksList';
import WeekView from '@/components/plan/WeekView';
import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import { formatKm } from '@/lib/pace';
import { forecastKm } from '@/lib/plan';

/**
 * The season's weeks: one week led by its day, this week by default, above the
 * season card the caller passes and a folded list of every week. Picking a week
 * shows it in place of this week until the visitor goes back; a week behind the
 * page holds no day rows for loads them first.
 */
export default function SeasonTimeline({
    weeks,
    forecast = null,
    detailByWeekStart,
    today,
    raceDate = null,
    raceCard = null,
    weekFocus,
    nextWeek = null,
    weekSize = null,
    focusDay = null,
    selectedDay = null,
    notice,
    onMove,
    onSkip,
    onUnskip,
    onLoadWeek,
    children,
}: Readonly<{
    weeks: SeasonSummaryWeek[];
    /** The weeks ahead as the plan will really ask for them; null while it loads. */
    forecast?: ForecastWeek[] | null;
    detailByWeekStart: Record<string, PlanWeek>;
    today: string;
    /** The goal race's date, passed down so its week is marked as one. */
    raceDate?: string | null;
    /** The goal race, drawn as the hero on its own day. */
    raceCard?: PlanRaceCard | null;
    /** The current week's adaptation verdict, shown as its note. */
    weekFocus: { headline: string; detail: string } | null;
    /** What this week's hot easy days do to next week. */
    nextWeek?: NextWeekOutlook | null;
    /** Why this week is the size it is. */
    weekSize?: WeekSize | null;
    /** The day the visitor arrived asking for, from `/plan?day=`. */
    focusDay?: string | null;
    /** The day the page opens on when no link asked for one. */
    selectedDay?: string | null;
    /** Something about the whole plan, said right under the hero. */
    notice?: ReactNode;
    onMove: (day: PlanDay, toDate: string, onMoved: () => void) => void;
    onSkip: (day: PlanDay) => void;
    onUnskip: (day: PlanDay) => void;
    /** Fetches a week behind's day rows; resolves whether it found any. */
    onLoadWeek: (weekStart: string) => Promise<boolean>;
    /** What stands between the open week and the list of weeks. */
    children?: ReactNode;
}>) {
    const current = weeks.find((week) => week.type === 'current') ?? null;
    const initialDay = focusDay ?? selectedDay;
    const [shownWeekStart, setShownWeekStart] = useState(
        () =>
            weeks.find((week) =>
                detailByWeekStart[week.week_start]?.days.some(
                    (day) => day.date === initialDay,
                ),
            )?.week_start ??
            current?.week_start ??
            null,
    );
    const [pendingFocusDay, setPendingFocusDay] = useState(focusDay);
    const [loadingWeekStart, setLoadingWeekStart] = useState<string | null>(
        null,
    );
    const viewRef = useRef<HTMLDivElement>(null);
    const pickedWeekStartRef = useRef<string | null>(null);

    if (current === null) {
        return null;
    }

    const shown =
        weeks.find((week) => week.week_start === shownWeekStart) ?? current;

    const next = weeks[weeks.indexOf(current) + 1];
    const nextKm = next === undefined ? null : forecastKm(next, forecast);

    const show = (weekStart: string) => {
        pickedWeekStartRef.current = weekStart;
        setShownWeekStart(weekStart);
        setPendingFocusDay(null);
        viewRef.current?.scrollIntoView({ block: 'start' });
    };

    const open = (weekStart: string) => {
        if (weekStart in detailByWeekStart) {
            show(weekStart);

            return;
        }
        if (loadingWeekStart !== null) {
            return;
        }
        pickedWeekStartRef.current = weekStart;
        setLoadingWeekStart(weekStart);
        void onLoadWeek(weekStart).then((loaded) => {
            setLoadingWeekStart(null);
            if (loaded && pickedWeekStartRef.current === weekStart) {
                show(weekStart);
            }
        });
    };

    return (
        <>
            <div ref={viewRef} className="scroll-mt-20">
                <WeekView
                    key={shown.week_start}
                    week={shown}
                    forecast={forecast}
                    weekNumber={weeks.indexOf(shown) + 1}
                    days={detailByWeekStart[shown.week_start]?.days ?? []}
                    today={today}
                    raceDate={raceDate}
                    raceCard={raceCard}
                    hardBudget={
                        detailByWeekStart[shown.week_start]?.hard_budget ?? null
                    }
                    focus={shown === current ? weekFocus : null}
                    nextWeek={shown === current ? nextWeek : null}
                    weekSize={shown === current ? weekSize : null}
                    focusDay={pendingFocusDay}
                    selectedDay={selectedDay}
                    notice={notice}
                    onBack={
                        shown === current
                            ? undefined
                            : () => show(current.week_start)
                    }
                    onMove={onMove}
                    onSkip={onSkip}
                    onUnskip={onUnskip}
                />
            </div>
            <PageContainer className="flex flex-col gap-4 pb-0">
                {children}
                <Card>
                    <FoldRow
                        title="season weeks"
                        aside={
                            nextKm !== null &&
                            `${formatKm(nextKm * 1000, 1)} km next`
                        }
                    >
                        <WeeksList
                            weeks={weeks}
                            forecast={forecast}
                            detailByWeekStart={detailByWeekStart}
                            shownWeekStart={shown.week_start}
                            loadingWeekStart={loadingWeekStart}
                            onShow={open}
                        />
                    </FoldRow>
                </Card>
            </PageContainer>
        </>
    );
}

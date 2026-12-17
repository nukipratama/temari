import { useRef, useState } from 'react';

import type { NextWeekOutlook } from '@/components/plan/NextWeekCard';
import type {
    ForecastWeek,
    PlanDay,
    PlanWeek,
    SeasonSummaryWeek,
} from '@/lib/plan';
import type { WeekSize } from '@/types/inertia';

import WeeksList from '@/components/plan/WeeksList';
import WeekView from '@/components/plan/WeekView';
import LaneStack from '@/components/ui/LaneStack';

/**
 * The season's weeks: one week laid out open, this week by default, above a
 * list of every week of the season. Picking a week shows it in place of this
 * week until the visitor goes back; a week behind the page holds no day rows
 * for loads them first.
 */
export default function SeasonTimeline({
    weeks,
    forecast = null,
    detailByWeekStart,
    today,
    raceDate = null,
    weekFocus,
    nextWeek = null,
    weekSize = null,
    focusDay = null,
    selectedDay = null,
    onMove,
    onSkip,
    onUnskip,
    onLoadWeek,
}: Readonly<{
    weeks: SeasonSummaryWeek[];
    /** The weeks ahead as the plan will really ask for them; null while it loads. */
    forecast?: ForecastWeek[] | null;
    detailByWeekStart: Record<string, PlanWeek>;
    today: string;
    /** The goal race's date, passed down so its week is marked as one. */
    raceDate?: string | null;
    /** The current week's adaptation verdict, shown as its note. */
    weekFocus: { headline: string; detail: string } | null;
    /** What this week's hot easy days do to next week. */
    nextWeek?: NextWeekOutlook | null;
    /** Why this week is the size it is. */
    weekSize?: WeekSize | null;
    /** The day the visitor arrived asking for, from `/plan?day=`. */
    focusDay?: string | null;
    /** The day selected earlier in this tab session. */
    selectedDay?: string | null;
    onMove: (day: PlanDay, toDate: string, onMoved: () => void) => void;
    onSkip: (day: PlanDay) => void;
    onUnskip: (day: PlanDay) => void;
    /** Fetches a week behind's day rows; resolves whether it found any. */
    onLoadWeek: (weekStart: string) => Promise<boolean>;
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
        <LaneStack>
            <div ref={viewRef} className="scroll-mt-4">
                <WeekView
                    key={shown.week_start}
                    week={shown}
                    forecast={forecast}
                    weekNumber={weeks.indexOf(shown) + 1}
                    days={detailByWeekStart[shown.week_start]?.days ?? []}
                    today={today}
                    raceDate={raceDate}
                    hardBudget={
                        detailByWeekStart[shown.week_start]?.hard_budget ?? null
                    }
                    focus={shown === current ? weekFocus : null}
                    nextWeek={shown === current ? nextWeek : null}
                    weekSize={shown === current ? weekSize : null}
                    focusDay={pendingFocusDay}
                    selectedDay={selectedDay}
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
            <WeeksList
                weeks={weeks}
                forecast={forecast}
                detailByWeekStart={detailByWeekStart}
                shownWeekStart={shown.week_start}
                loadingWeekStart={loadingWeekStart}
                onShow={open}
            />
        </LaneStack>
    );
}

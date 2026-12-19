import { ArrowLeft } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';

import type {
    EditablePlanDay,
    ForecastWeek,
    HardBudget,
    PlanDay,
    SeasonSummaryWeek,
} from '@/lib/plan';
import type { WeekSize } from '@/types/inertia';

import DayDetail, {
    DayHeadline,
    hasDayDetail,
} from '@/components/plan/DayDetail';
import { DeltaPair } from '@/components/plan/DeltaPair';
import HardMinuteWallet from '@/components/plan/HardMinuteWallet';
import NextWeekCard, {
    type NextWeekOutlook,
} from '@/components/plan/NextWeekCard';
import WeekChanges from '@/components/plan/WeekChanges';
import WeekSizeLine from '@/components/plan/WeekSizeLine';
import WeekStrip from '@/components/plan/WeekStrip';
import FlagWrong from '@/components/temari/FlagWrong';
import Chip from '@/components/ui/Chip';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { useDayRecommendationToken } from '@/hooks/useDayRecommendationToken';
import { useRecommendationView } from '@/hooks/useRecommendationView';
import { rememberPlanSelectedDay } from '@/lib/navigationMemory';
import { formatKm, formatNaiveMonthDayId, weekRangeLabel } from '@/lib/pace';
import {
    complianceTally,
    computeAdherence,
    deltaDirection,
    forecastKm,
    isRaceWeek,
    weekdayLabel,
} from '@/lib/plan';

function initialDate(
    days: PlanDay[],
    today: string,
    focusDay: string | null,
): string | null {
    const pick =
        days.find((day) => day.date === focusDay) ??
        days.find((day) => day.date === today) ??
        days.find(
            (day) =>
                day.session_type !== 'rest' &&
                day.status === 'planned' &&
                !day.skipped,
        ) ??
        days[0];

    return pick?.date ?? null;
}

/**
 * What sets this week apart from the one before it, in words rather than in a
 * bar colour: a scheduled step down, or the week the goal race lands in.
 */
function WeekMarks({
    phase,
    raceWeek,
}: Readonly<{ phase: string; raceWeek: boolean }>) {
    if (phase !== 'deload' && !raceWeek) {
        return null;
    }

    return (
        <span className="flex flex-wrap items-center gap-1.5">
            {phase === 'deload' && <Chip>deload week</Chip>}
            {raceWeek && <Chip tone="horizon">race week</Chip>}
        </span>
    );
}

/** How far the days' own km may sit from the week's forecast before the gap is worth explaining. */
const FORECAST_GAP_KM = 0.5;

function WeekFigure({
    week,
    forecast,
}: Readonly<{ week: SeasonSummaryWeek; forecast: ForecastWeek[] | null }>) {
    if (week.type === 'lookahead') {
        const km = forecastKm(week, forecast);

        return km === null ? (
            <span
                aria-hidden
                className="skeleton inline-block h-3 w-24 rounded-xs"
            />
        ) : (
            `forecast ${formatKm(km * 1000, 1)} km`
        );
    }

    const target = `${formatKm(week.planned_km * 1000, 1)} km target`;

    return week.eased_from_km == null ? (
        target
    ) : (
        <DeltaPair
            from={formatKm(week.eased_from_km * 1000, 1)}
            to={target}
            direction={deltaDirection(week.eased_from_km, week.planned_km)}
        />
    );
}

/**
 * One week laid out open: its header, how it has gone so far, the week's
 * adaptation note in full, a strip of seven day tiles and, below it, the
 * selected day's panel. Opens on the day `/plan?day=` asked for or the day
 * selected earlier in this tab session when either falls in this week, else
 * today, else the first session still to run, else the first day.
 */
export default function WeekView({
    week,
    forecast = null,
    weekNumber,
    days,
    today,
    raceDate = null,
    hardBudget = null,
    focus,
    nextWeek = null,
    weekSize = null,
    focusDay = null,
    selectedDay = null,
    onBack,
    onMove,
    onSkip,
    onUnskip,
}: Readonly<{
    week: SeasonSummaryWeek;
    /** The weeks ahead as the plan will really ask for them; null while it loads. */
    forecast?: ForecastWeek[] | null;
    weekNumber: number;
    days: EditablePlanDay[];
    today: string;
    /** The goal race's date, so the week holding it can say so. */
    raceDate?: string | null;
    /** This week's hard minutes against its locked cap; the current week only. */
    hardBudget?: HardBudget | null;
    /** The periodizer's adaptation verdict for this week, where one exists. */
    focus: { headline: string; detail: string } | null;
    /** What this week's hot easy days do to next week; the current week only. */
    nextWeek?: NextWeekOutlook | null;
    /** Why this week is the size it is; the current week only. */
    weekSize?: WeekSize | null;
    /** The day the visitor arrived asking for, from `/plan?day=`. */
    focusDay?: string | null;
    /** The day selected earlier in this tab session. */
    selectedDay?: string | null;
    /** Returns to the current week; set only while another week is shown. */
    onBack?: () => void;
    onMove: (day: PlanDay, toDate: string, onMoved: () => void) => void;
    onSkip: (day: PlanDay) => void;
    onUnskip: (day: PlanDay) => void;
}>) {
    const baseId = useId();
    const panelId = `${baseId}-panel`;
    const tabId = (date: string) => `${baseId}-day-${date}`;
    const [selectedDate, setSelectedDate] = useState(() =>
        initialDate(days, today, focusDay ?? selectedDay),
    );
    const panelRef = useRef<HTMLDivElement>(null);
    const focusHere = days.some((day) => day.date === focusDay);

    useEffect(() => {
        if (focusHere) {
            panelRef.current?.scrollIntoView({ block: 'center' });
        }
    }, [focusHere]);

    const selected = days.find((day) => day.date === selectedDate) ?? null;
    const recommendationToken = useDayRecommendationToken(selected);
    useRecommendationView(panelRef, recommendationToken);
    const selectDate = (date: string) => {
        setSelectedDate(date);
        rememberPlanSelectedDay(date);
    };
    const tally = complianceTally(days);
    const adherence = computeAdherence(days);
    const weekForecastKm =
        week.type === 'lookahead' ? forecastKm(week, forecast) : null;
    const daysKm = days.reduce((km, day) => km + day.distance_km, 0);
    const daysMissForecast =
        days.length > 0 &&
        weekForecastKm !== null &&
        Math.abs(weekForecastKm - daysKm) >= FORECAST_GAP_KM;

    return (
        <section aria-label={`week ${weekNumber}`}>
            {onBack && (
                <div className="pb-3">
                    <PillButton onClick={onBack} tone="muted" size="xs">
                        <Icon icon={ArrowLeft} className="size-3" aria-hidden />
                        back to this week
                    </PillButton>
                </div>
            )}
            {hardBudget && (
                <div className="mb-4 border-b border-dashed border-border pb-4">
                    <HardMinuteWallet budget={hardBudget} />
                </div>
            )}
            <div className="flex items-center gap-3">
                <span className="w-16 flex-none text-label-micro text-text-2">
                    Week {weekNumber}
                </span>
                <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-2">
                        <span className="text-sm font-semibold text-foreground">
                            {weekRangeLabel(week.week_start)}
                        </span>
                        <WeekMarks
                            phase={week.phase}
                            raceWeek={isRaceWeek(week.week_start, raceDate)}
                        />
                    </span>
                    <span className="mt-0.5 block text-label-micro text-text-3">
                        <WeekFigure week={week} forecast={forecast} /> ·{' '}
                        {week.sessions} sessions
                        {adherence != null && ` · ${adherence}%`}
                    </span>
                </span>
            </div>
            <div className="mt-3 flex flex-col gap-3">
                {weekSize && <WeekSizeLine weekSize={weekSize} />}
                {daysMissForecast && (
                    <p className="text-sm text-text-2">
                        the days below are sized from where you are now. the
                        forecast is where they should be by then.
                    </p>
                )}
                {tally !== '' && (
                    <p className="text-xs text-text-2">
                        {tally}
                        {week.type === 'current' && ' so far'}
                    </p>
                )}
                {focus && (
                    <div className="rounded-md bg-muted pad-panel">
                        <p className="text-sm font-semibold text-foreground">
                            {focus.headline}
                        </p>
                        <p className="mt-1 text-sm leading-relaxed text-text-2">
                            {focus.detail}
                        </p>
                    </div>
                )}
                <WeekChanges days={days} onSelect={selectDate} />
                {nextWeek !== null && <NextWeekCard outlook={nextWeek} />}
                {days.length > 0 && (
                    <WeekStrip
                        days={days}
                        today={today}
                        selectedDate={selectedDate}
                        onSelect={selectDate}
                        tabId={tabId}
                        panelId={panelId}
                    />
                )}
                {selected !== null && (
                    <div
                        ref={panelRef}
                        role="tabpanel"
                        id={panelId}
                        aria-labelledby={tabId(selected.date)}
                        className="border-t border-dashed border-border pt-3"
                    >
                        <div className="flex items-start gap-2">
                            <div className="min-w-0 flex-1">
                                <p className="text-label-micro text-text-3">
                                    {weekdayLabel(selected.date)} ·{' '}
                                    {formatNaiveMonthDayId(selected.date)}
                                    {selected.date === today && ' · today'}
                                </p>
                                <div className="mt-1">
                                    <DayHeadline day={selected} />
                                </div>
                            </div>
                            <FlagWrong
                                subjectType="plan_day"
                                subjectId={selected.id}
                                label="flag this day"
                                flagged={selected.flagged === true}
                            />
                        </div>
                        {hasDayDetail(selected) && (
                            <div className="mt-3">
                                <DayDetail
                                    key={selected.date}
                                    day={selected}
                                    weekDays={days}
                                    onMove={(toDate) =>
                                        onMove(selected, toDate, () =>
                                            selectDate(toDate),
                                        )
                                    }
                                    onSkip={() => onSkip(selected)}
                                    onUnskip={() => onUnskip(selected)}
                                />
                            </div>
                        )}
                    </div>
                )}
            </div>
        </section>
    );
}

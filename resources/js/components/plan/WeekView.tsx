import { ArrowLeft } from 'lucide-react';
import { type ReactNode, useId, useRef, useState } from 'react';

import type {
    EditablePlanDay,
    ForecastWeek,
    HardBudget,
    PlanDay,
    SeasonSummaryWeek,
} from '@/lib/plan';
import type { PlanRaceCard, WeekSize } from '@/types/inertia';

import DayHero from '@/components/plan/DayHero';
import { DeltaPair } from '@/components/plan/DeltaPair';
import FoldRow from '@/components/plan/FoldRow';
import HardMinuteWallet, {
    HardMinuteLegend,
} from '@/components/plan/HardMinuteWallet';
import NextWeekCard, {
    type NextWeekOutlook,
} from '@/components/plan/NextWeekCard';
import WeekChanges from '@/components/plan/WeekChanges';
import WeekSizeLine from '@/components/plan/WeekSizeLine';
import WeekStrip from '@/components/plan/WeekStrip';
import EffortHero from '@/components/temari/EffortHero';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import PillButton from '@/components/ui/PillButton';
import { useDayRecommendationToken } from '@/hooks/useDayRecommendationToken';
import { useRecommendationView } from '@/hooks/useRecommendationView';
import { rememberPlanSelectedDay } from '@/lib/navigationMemory';
import { weekRangeLabel } from '@/lib/pace';
import {
    complianceTally,
    computeAdherence,
    deltaDirection,
    forecastKm,
    isRaceWeek,
    stillToRun,
} from '@/lib/plan';
import { PHASE_LABEL, seasonPhaseKey } from '@/lib/planPhases';

/** The divider the lines under the bars share. */
const LINE = 'border-t border-dashed border-border pt-3';

/** How far the days' own km may sit from the week's forecast before the gap is worth explaining. */
const FORECAST_GAP_KM = 0.5;

const kmFigure = (km: number): string => (km === 0 ? '0' : km.toFixed(1));

function initialDate(
    days: PlanDay[],
    today: string,
    askedFor: string | null,
): string | null {
    const pick =
        days.find((day) => day.date === askedFor) ??
        days.find((day) => stillToRun(day, today)) ??
        days.find((day) => day.date === today) ??
        days.find((day) => day.session_type !== 'rest') ??
        days[0];

    return pick?.date ?? null;
}

function WeekTitle({
    week,
    forecast,
}: Readonly<{ week: SeasonSummaryWeek; forecast: number | null }>) {
    if (week.type !== 'lookahead') {
        return `${kmFigure(week.actual_km ?? 0)} km ${week.type === 'current' ? 'this week' : 'run'}`;
    }

    return forecast === null ? (
        <span
            aria-hidden
            className="skeleton inline-block h-5 w-36 rounded-xs"
        />
    ) : (
        `${kmFigure(forecast)} km forecast`
    );
}

/** "of 35.9 · base", with the original target beside an eased one and race week named. */
function WeekTarget({
    week,
    raceWeek,
}: Readonly<{ week: SeasonSummaryWeek; raceWeek: boolean }>) {
    const phaseKey = seasonPhaseKey(week);

    return (
        <p className="type-label text-text-2">
            {week.type !== 'lookahead' && (
                <>
                    of{' '}
                    {week.eased_from_km == null ? (
                        week.planned_km.toFixed(1)
                    ) : (
                        <DeltaPair
                            from={week.eased_from_km.toFixed(1)}
                            to={week.planned_km.toFixed(1)}
                            direction={deltaDirection(
                                week.eased_from_km,
                                week.planned_km,
                            )}
                            quiet
                        />
                    )}
                    {' · '}
                </>
            )}
            {PHASE_LABEL[phaseKey] ?? phaseKey}
            {raceWeek && ' · race week'}
        </p>
    );
}

/**
 * One week of the plan, led by one of its days: that day as the page's hero,
 * then the week's total, its seven bars, and the lines that explain it. Opens
 * on the day `/plan?day=` asked for or the one the page selects (today while it
 * carries advice, else the day picked earlier in this tab session) when that
 * falls in this week, else the next session to run, else today, else the week's
 * first session. Picking a bar switches the hero.
 */
export default function WeekView({
    week,
    forecast = null,
    weekNumber,
    days,
    today,
    raceDate = null,
    raceCard = null,
    hardBudget = null,
    focus,
    nextWeek = null,
    weekSize = null,
    focusDay = null,
    selectedDay = null,
    notice,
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
    /** The goal race, drawn as the hero on its own day. */
    raceCard?: PlanRaceCard | null;
    /** This week's hard minutes against its locked cap; the current week only. */
    hardBudget?: HardBudget | null;
    /** The periodizer's adaptation verdict for this week, where it changed something. */
    focus: { headline: string; detail: string } | null;
    /** What this week's hot easy days do to next week; the current week only. */
    nextWeek?: NextWeekOutlook | null;
    /** Why this week is the size it is; the current week only. */
    weekSize?: WeekSize | null;
    /** The day the visitor arrived asking for, from `/plan?day=`. */
    focusDay?: string | null;
    /** The day the page opens on when no link asked for one. */
    selectedDay?: string | null;
    /** Something about the whole plan, said right under the hero. */
    notice?: ReactNode;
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
    const heroRef = useRef<HTMLDivElement>(null);

    const selected = days.find((day) => day.date === selectedDate) ?? null;
    const recommendationToken = useDayRecommendationToken(selected);
    useRecommendationView(heroRef, recommendationToken);
    const selectDate = (date: string) => {
        setSelectedDate(date);
        rememberPlanSelectedDay(date);
    };
    const nextDate =
        week.type === 'current'
            ? (days.find((day) => stillToRun(day, today))?.date ?? null)
            : null;
    const overCap = hardBudget !== null && hardBudget.left_minutes <= 0;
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
            {selected === null ? (
                <div className="page-hero">
                    <EffortHero
                        tone="rest"
                        voice="no days laid out for this week."
                    />
                </div>
            ) : (
                <DayHero
                    key={selected.date}
                    ref={heroRef}
                    id={panelId}
                    labelledBy={tabId(selected.date)}
                    day={selected}
                    weekDays={days}
                    today={today}
                    raceCard={raceCard}
                    nextDate={nextDate}
                    onMove={(toDate) =>
                        onMove(selected, toDate, () => selectDate(toDate))
                    }
                    onSkip={() => onSkip(selected)}
                    onUnskip={() => onUnskip(selected)}
                />
            )}
            <PageContainer className="flex flex-col gap-3 pb-0">
                {notice}
                {onBack && (
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <PillButton onClick={onBack} tone="muted" size="xs">
                            <Icon
                                icon={ArrowLeft}
                                className="size-3"
                                aria-hidden
                            />
                            back to this week
                        </PillButton>
                        <p className="type-label text-text-2">
                            {weekRangeLabel(week.week_start)}
                        </p>
                    </div>
                )}
                <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                    <h2 className="type-title">
                        <WeekTitle week={week} forecast={weekForecastKm} />
                    </h2>
                    <WeekTarget
                        week={week}
                        raceWeek={isRaceWeek(week.week_start, raceDate)}
                    />
                </div>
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
                {overCap && <HardMinuteWallet budget={hardBudget} />}
                <WeekChanges
                    days={days}
                    onSelect={(date) => {
                        selectDate(date);
                        heroRef.current?.scrollIntoView({ block: 'start' });
                    }}
                    className={LINE}
                />
                <FoldRow title="why this week" className={LINE}>
                    <div className="flex flex-col gap-3">
                        {hardBudget && !overCap && (
                            <HardMinuteWallet budget={hardBudget} />
                        )}
                        {hardBudget && <HardMinuteLegend budget={hardBudget} />}
                        {weekSize && <WeekSizeLine weekSize={weekSize} />}
                        <p className="type-label text-text-2">
                            week {weekNumber}, {weekRangeLabel(week.week_start)}{' '}
                            · {week.sessions} sessions
                            {adherence != null && ` · ${adherence}%`}
                            {tally !== '' && (
                                <span className="block">
                                    {tally}
                                    {week.type === 'current' && ' so far'}
                                </span>
                            )}
                        </p>
                        {daysMissForecast && (
                            <p className="text-sm text-text-2">
                                the days above are sized from where you are now.
                                the forecast is where they should be by then.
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
                        {nextWeek !== null && (
                            <NextWeekCard outlook={nextWeek} />
                        )}
                    </div>
                </FoldRow>
            </PageContainer>
        </section>
    );
}

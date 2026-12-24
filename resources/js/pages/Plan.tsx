import { Head, Link, router } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useMemo, useState } from 'react';

import type { NextWeekOutlook } from '@/components/plan/NextWeekCard';
import type { SeasonGoal } from '@/components/plan/SeasonGoalsRow';
import type {
    ForecastWeek,
    PlanDay,
    PlanWeek,
    SeasonSummaryWeek,
} from '@/lib/plan';
import type {
    LongestRunShortfall,
    PlanRaceCard as PlanRaceCardPayload,
    PlanRecalibrationState,
    RaceOutcomeCandidate,
    WeekSize,
} from '@/types/inertia';

import AddRacePrompt from '@/components/plan/AddRacePrompt';
import PlanRaceCard, { leadsWithRace } from '@/components/plan/PlanRaceCard';
import RegenerateButton from '@/components/plan/RegenerateButton';
import SeasonHeaderCard from '@/components/plan/SeasonHeaderCard';
import SeasonTimeline from '@/components/plan/SeasonTimeline';
import EffortHero from '@/components/temari/EffortHero';
import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import { showToast } from '@/hooks/useToast';
import { appLayout } from '@/layouts/appLayout';
import { readPlanSelectedDay } from '@/lib/navigationMemory';
import { useTodayIso } from '@/lib/pace';
import {
    planEditLanded,
    safetyAdvice,
    weekdayLabel,
    withSessionSkipped,
} from '@/lib/plan';

interface SeasonSummary {
    starts_at: string;
    ends_at: string;
    week_index: number;
    total_weeks: number;
    under_ready_line: string | null;
    goals: SeasonGoal[];
}

interface PlanAdaptation {
    reason: string;
    headline: string;
    detail: string;
    deload: boolean;
    /** False on a week the plan left as written. */
    changed: boolean;
}

interface PlanProps {
    race: { race_date: string; name: string | null } | null;
    raceCard: PlanRaceCardPayload | null;
    raceSupportedTimeSec?: number | null;
    raceOutcomeCandidate?: RaceOutcomeCandidate | null;
    sessionsPerWeek: number;
    weeks: PlanWeek[];
    /** A week older than `weeks` holds, asked for with `?week=` on a partial reload. */
    pastWeek?: PlanWeek | null;
    season: SeasonSummary | null;
    seasonSummary: SeasonSummaryWeek[];
    /** The weeks ahead as the plan will really ask for them; undefined until it loads. */
    forecast?: ForecastWeek[];
    /** Undefined until it loads; null when the longest run gets far enough for the race. */
    longestRun?: LongestRunShortfall | null;
    seasonAdherencePct: number | null;
    adaptation: PlanAdaptation | null;
    /** What this week's hot easy days do to next week; null while nothing is at stake. */
    nextWeek?: NextWeekOutlook | null;
    weekSize?: WeekSize | null;
    /** Served from App\Support\TrainingDisclaimer, shared with the legal pages. */
    disclaimerLine: string;
    /** Seconds left before Regenerate may run again, or null when it's free to click. */
    regenerateCooldownSeconds?: number | null;
    planRecalibration?: PlanRecalibrationState;
}

const PLAN_WRITE_PROPS = [
    'weeks',
    'seasonSummary',
    'forecast',
    'longestRun',
    'seasonAdherencePct',
    'adaptation',
    'weekSize',
    'flash',
];

const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;

/** The day Home's week card asked for, when it asked for a readable one. */
function requestedDay(): string | null {
    const day = new URLSearchParams(window.location.search).get('day');

    return day !== null && ISO_DATE.test(day) ? day : null;
}

export default function Plan({
    race,
    raceCard,
    raceSupportedTimeSec,
    raceOutcomeCandidate,
    sessionsPerWeek,
    weeks,
    season,
    seasonSummary,
    forecast,
    longestRun,
    seasonAdherencePct,
    adaptation,
    nextWeek = null,
    weekSize = null,
    disclaimerLine,
    regenerateCooldownSeconds = null,
    planRecalibration,
}: Readonly<PlanProps>) {
    const today = useTodayIso();
    const [focusDay] = useState(requestedDay);
    const advisedToday = weeks.some((week) =>
        week.days.some((day) => safetyAdvice(day, today) !== null),
    );
    const selectedDay =
        focusDay ?? (advisedToday ? today : readPlanSelectedDay());

    const [pastWeeks, setPastWeeks] = useState<PlanWeek[]>([]);

    const detailByWeekStart = useMemo(
        () =>
            Object.fromEntries(
                [...pastWeeks, ...weeks].map((week) => [week.week_start, week]),
            ),
        [pastWeeks, weeks],
    );

    const loadPastWeek = (weekStart: string) =>
        new Promise<boolean>((resolve) => {
            router.reload({
                only: ['pastWeek'],
                data: { week: weekStart },
                preserveUrl: true,
                onSuccess: (page) => {
                    const week = (page.props as Partial<PlanProps>).pastWeek;
                    if (week) {
                        setPastWeeks((loaded) => [...loaded, week]);
                    }
                    resolve(Boolean(week));
                },
                onFinish: () => resolve(false),
            });
        });

    const writeSession = (
        day: PlanDay,
        data: Record<string, boolean | string>,
        {
            landed,
            failed,
            optimistic,
            onLanded,
        }: {
            landed: string;
            failed: string;
            optimistic?: (weeks: PlanWeek[]) => PlanWeek[];
            onLanded?: () => void;
        },
    ) => {
        router.patch(`/plan/sessions/${day.id}`, data, {
            preserveScroll: true,
            only: PLAN_WRITE_PROPS,
            optimistic:
                optimistic &&
                ((props) => ({
                    weeks: optimistic((props as unknown as PlanProps).weeks),
                })),
            onSuccess: (page) => {
                if (planEditLanded(page)) {
                    showToast(landed);
                    onLanded?.();
                }
            },
            onError: () => showToast(failed),
            onHttpException: () => {
                showToast(failed);

                return false;
            },
            onNetworkError: () => {
                showToast(failed);

                return false;
            },
        });
    };

    const moveSession = (day: PlanDay, toDate: string, onMoved: () => void) =>
        writeSession(
            day,
            { date: toDate },
            {
                landed: `moved to ${weekdayLabel(toDate)}`,
                failed: "couldn't move, try again",
                onLanded: onMoved,
            },
        );

    const skipSession = (day: PlanDay) =>
        writeSession(
            day,
            { skipped: true },
            {
                landed: 'skipped',
                failed: "couldn't skip, try again",
                optimistic: (current) =>
                    withSessionSkipped(current, day.id, true),
            },
        );

    const unskipSession = (day: PlanDay) =>
        writeSession(
            day,
            { skipped: false, pinned: false },
            {
                landed: 'restored',
                failed: "couldn't restore, try again",
                optimistic: (current) =>
                    withSessionSkipped(current, day.id, false),
            },
        );

    const hasPlan = weeks.length > 0 && season !== null;
    const recheckNotice = planRecalibration?.pending && (
        <Card
            role="status"
            padding="panel"
            className="flex items-start gap-2 text-sm"
        >
            <Icon
                icon={RefreshCw}
                className="mt-0.5 size-4 flex-none text-horizon-ink"
                aria-hidden
            />
            <div>
                <p className="font-semibold">rechecking your plan</p>
                <p className="mt-0.5 leading-relaxed text-text-2">
                    the current plan stays in place while your latest HR zones
                    are applied.
                </p>
            </div>
        </Card>
    );
    const goalRace = leadsWithRace(raceCard) && (
        <PlanRaceCard
            card={raceCard}
            supportedTimeSec={raceSupportedTimeSec}
            candidate={raceOutcomeCandidate}
            longestRun={longestRun}
        />
    );

    return (
        <>
            <Head title="Plan" />
            <h1 className="sr-only">plan</h1>
            {hasPlan ? (
                <SeasonTimeline
                    weeks={seasonSummary}
                    forecast={forecast ?? null}
                    detailByWeekStart={detailByWeekStart}
                    today={today}
                    raceDate={race?.race_date ?? null}
                    raceCard={raceCard}
                    weekFocus={adaptation?.changed ? adaptation : null}
                    nextWeek={nextWeek}
                    weekSize={weekSize}
                    focusDay={focusDay}
                    selectedDay={selectedDay}
                    notice={recheckNotice}
                    onMove={moveSession}
                    onSkip={skipSession}
                    onUnskip={unskipSession}
                    onLoadWeek={loadPastWeek}
                >
                    <SeasonHeaderCard
                        weekIndex={season.week_index}
                        totalWeeks={season.total_weeks}
                        adherencePct={seasonAdherencePct}
                        weeks={seasonSummary}
                        raceCard={raceCard}
                        race={goalRace}
                        underReadyLine={season.under_ready_line}
                        goals={season.goals}
                    />
                </SeasonTimeline>
            ) : (
                <>
                    <div className="page-hero">
                        <EffortHero
                            tone="rest"
                            voice="no plan yet, regenerate and i'll lay out the weeks ahead."
                            action={
                                <RegenerateButton
                                    primary
                                    cooldownSeconds={regenerateCooldownSeconds}
                                />
                            }
                        />
                    </div>
                    <PageContainer className="flex flex-col gap-4 pb-0">
                        {recheckNotice}
                        <Card>{goalRace || <AddRacePrompt />}</Card>
                    </PageContainer>
                </>
            )}
            <PageContainer>
                <div className="flex items-center justify-between gap-3">
                    <p className="type-label text-text-2">
                        {sessionsPerWeek} sessions a week
                    </p>
                    {hasPlan && (
                        <RegenerateButton
                            cooldownSeconds={regenerateCooldownSeconds}
                        />
                    )}
                </div>
                <footer className="mt-4 border-t border-border pt-3 text-xs text-text-3">
                    {disclaimerLine}{' '}
                    <Link
                        href="/training-disclaimer"
                        className="active:opacity-70 focus-ring hit-area text-text-2 underline underline-offset-2 hover:text-foreground"
                    >
                        the full disclaimer
                    </Link>
                </footer>
            </PageContainer>
        </>
    );
}

Plan.layout = appLayout;

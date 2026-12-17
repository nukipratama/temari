import { ChevronRight, LoaderCircle } from 'lucide-react';

import type { ForecastWeek, PlanWeek, SeasonSummaryWeek } from '@/lib/plan';

import Chip from '@/components/ui/Chip';
import Eyebrow from '@/components/ui/Eyebrow';
import { Icon } from '@/components/ui/Icon';
import Skeleton from '@/components/ui/Skeleton';
import { cn } from '@/lib/cn';
import { formatKm, weekRangeLabel } from '@/lib/pace';
import { forecastKm } from '@/lib/plan';
import { PHASE_LABEL, phaseGroupKey } from '@/lib/planPhases';

function WeekKm({
    week,
    forecast,
}: Readonly<{ week: SeasonSummaryWeek; forecast: ForecastWeek[] | null }>) {
    const km = {
        history: week.actual_km,
        current: week.planned_km,
        lookahead: forecastKm(week, forecast),
    }[week.type];

    if (km === null) {
        return week.type === 'lookahead' ? (
            <Skeleton className="h-3 w-12" />
        ) : (
            '—'
        );
    }

    return `${formatKm(km * 1000, 1)} km`;
}

/**
 * Every week of the season as one compact row: its number, dates, phase and
 * km (what was run for a week behind, this week's target, a forecast for the
 * weeks ahead), plus the adherence of a scored week behind. A row the page holds day rows for, or a
 * week behind it can load them for, is a button that shows that week above;
 * the rest are plain summary rows.
 */
export default function WeeksList({
    weeks,
    forecast = null,
    detailByWeekStart,
    shownWeekStart,
    loadingWeekStart = null,
    onShow,
}: Readonly<{
    weeks: SeasonSummaryWeek[];
    /** The weeks ahead as the plan will really ask for them; null while it loads. */
    forecast?: ForecastWeek[] | null;
    detailByWeekStart: Record<string, PlanWeek>;
    shownWeekStart: string;
    /** A week behind whose day rows are on their way. */
    loadingWeekStart?: string | null;
    onShow: (weekStart: string) => void;
}>) {
    const firstAhead = weeks.findIndex((week) => week.type === 'lookahead');
    const ahead = firstAhead === -1 ? weeks.length : firstAhead;

    const row = (week: SeasonSummaryWeek, index: number) => {
        const detail = detailByWeekStart[week.week_start] ?? null;
        const shown = week.week_start === shownWeekStart;
        const loading = week.week_start === loadingWeekStart;

        const content = (
            <>
                <span className="w-16 flex-none text-label-micro text-text-2">
                    Week {index + 1}
                </span>
                <span className="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="text-sm font-semibold text-foreground">
                        {weekRangeLabel(week.week_start)}
                    </span>
                    <Chip>
                        {PHASE_LABEL[phaseGroupKey(week)] ?? week.phase}
                    </Chip>
                    {week.type === 'current' && (
                        <span className="text-label-micro text-horizon-ink">
                            this week
                        </span>
                    )}
                </span>
                <span className="flex-none text-right font-mono text-xs tabular-nums text-text-2">
                    <WeekKm week={week} forecast={forecast} />
                    {week.adherence_pct !== null && (
                        <span className="block">{week.adherence_pct}%</span>
                    )}
                </span>
            </>
        );

        return (
            <li key={week.week_start}>
                {detail === null && week.type !== 'history' ? (
                    <div className="flex items-center gap-3 py-2.5 pr-11 pl-4">
                        {content}
                    </div>
                ) : (
                    <button
                        type="button"
                        aria-pressed={shown}
                        aria-busy={loading}
                        onClick={() => onShow(week.week_start)}
                        className={cn(
                            'pressable focus-ring flex w-full items-center gap-3 border-l-2 py-2.5 pr-4 pl-3.5 text-left transition-colors hover:bg-muted',
                            shown ? 'border-icon-accent' : 'border-transparent',
                        )}
                    >
                        {content}
                        <Icon
                            icon={loading ? LoaderCircle : ChevronRight}
                            className={cn(
                                'size-4 flex-none text-text-2',
                                loading && 'animate-spin',
                            )}
                            aria-hidden
                        />
                    </button>
                )}
            </li>
        );
    };

    return (
        <div>
            <Eyebrow as="h2" token="small" className="mb-2.5 text-foreground">
                Season weeks
            </Eyebrow>
            <ol
                aria-label="season weeks"
                className="divide-y divide-dashed divide-border"
            >
                {weeks.slice(0, ahead).map(row)}
            </ol>
            {ahead < weeks.length && (
                <>
                    <div className="border-t border-dashed border-border py-3">
                        <h3 className="text-label-micro text-text-2">
                            forecast
                        </h3>
                        <p className="mt-1 text-sm text-text-2">
                            what the plan will ask for if you run each week as
                            planned.
                        </p>
                    </div>
                    <ol
                        aria-label="weeks ahead, forecast"
                        className="divide-y divide-dashed divide-border border-t border-dashed border-border"
                    >
                        {weeks
                            .slice(ahead)
                            .map((week, index) => row(week, ahead + index))}
                    </ol>
                </>
            )}
        </div>
    );
}

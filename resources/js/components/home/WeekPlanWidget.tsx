import { Link } from '@inertiajs/react';

import type {
    WeekPlan,
    WeekPlanDay,
    WeeklySnapshot,
    WeekSize,
} from '@/types/inertia';

import {
    DAY_CELL_CLASS,
    DayCellBody,
    kmFigure,
    weekBarScaleKm,
} from '@/components/plan/DayCell';
import { ChangeRow } from '@/components/plan/DeltaPair';
import WeekSizeLine from '@/components/plan/WeekSizeLine';
import { useCountUp } from '@/hooks/useCountUp';
import { cn } from '@/lib/cn';
import { useTodayIso } from '@/lib/pace';
import { deltaDirection, ranHot, weekdayLabel } from '@/lib/plan';
import { PHASE_LABEL, seasonPhaseKey } from '@/lib/planPhases';

const STATUS_LABEL: Record<string, string> = {
    planned: 'upcoming',
    done: 'done',
    partial: 'partial',
    missed: 'missed',
    overreached: 'overreached',
    hot: 'ran hot',
    skip: 'skipped',
};

/** Native-tooltip + accessible detail for a day cell: status, the 0-100
 *  compliance score when one exists, and whether a rest day got run anyway. */
function dayDetail(day: WeekPlanDay): string {
    const restKept =
        day.session_type === 'rest' && !day.ran_anyway && !day.skipped;
    const verdict = ranHot(day) ? 'hot' : day.status;
    const status = day.skipped ? 'skip' : verdict;
    const parts = [restKept ? 'rest' : (STATUS_LABEL[status] ?? status)];
    if (day.session_type !== 'rest') {
        parts.push(
            `planned ${kmFigure(day.prescribed_km ?? day.distance_km)} km`,
        );
    }
    if (day.actual_km !== null) {
        parts.push(`ran ${kmFigure(day.actual_km)} km`);
    }
    if (day.compliance_score !== null) {
        parts.push(`${day.compliance_score}%`);
    }
    if (day.ran_anyway) {
        parts.push('ran anyway');
    }
    return parts.join(' · ');
}

function DayCell({
    day,
    today,
    scaleKm,
}: Readonly<{
    day: WeekPlanDay;
    today: string;
    scaleKm: number;
}>) {
    return (
        <li title={dayDetail(day)}>
            <Link
                href={`/plan?day=${day.date}`}
                aria-label={`${weekdayLabel(day.date)} · ${dayDetail(day)}`}
                className={cn(
                    'pressable',
                    DAY_CELL_CLASS,
                    day.date === today &&
                        'ring-[1.5px] ring-inset ring-icon-accent',
                )}
            >
                <DayCellBody day={day} today={today} scaleKm={scaleKm} />
            </Link>
        </li>
    );
}

/**
 * The week at a glance: what has been run against what the plan asks for, why
 * the week changed size when it did, and seven day bars, each opening its day
 * in Plan. Plan fields are exactly `CurrentWeekPlanBuilder::forUser()`'s shape,
 * the same computation Plan's own week rows use; the actuals are the week's
 * `WeeklySnapshot`.
 */
export default function WeekPlanWidget({
    weekPlan,
    snapshot,
    weekSize = null,
}: Readonly<{
    weekPlan: WeekPlan;
    snapshot: WeeklySnapshot | null;
    /** Why this week is the size it is; null in a week when nothing changed. */
    weekSize?: WeekSize | null;
}>) {
    const todayIso = useTodayIso();
    const scaleKm = weekBarScaleKm(weekPlan.days);
    const actualKm = snapshot?.distance_km ?? 0;
    const actualTweened = useCountUp(actualKm);
    const phaseKey = seasonPhaseKey(weekPlan);

    return (
        <section>
            <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                <h2 className="type-title">
                    {actualKm === 0 ? '0' : actualTweened.toFixed(1)} km this
                    week
                </h2>
                <p className="type-label text-text-2">
                    of {weekPlan.planned_km_this_week.toFixed(1)} ·{' '}
                    {PHASE_LABEL[phaseKey] ?? phaseKey}
                </p>
            </div>
            {weekPlan.planned_km_eased_from !== null && (
                <ChangeRow
                    className="mt-1"
                    label="km"
                    from={weekPlan.planned_km_eased_from.toFixed(1)}
                    to={weekPlan.planned_km_this_week.toFixed(1)}
                    direction={deltaDirection(
                        weekPlan.planned_km_eased_from,
                        weekPlan.planned_km_this_week,
                    )}
                    tag="eased"
                />
            )}
            {weekSize !== null && (
                <div className="mt-2">
                    <WeekSizeLine weekSize={weekSize} />
                </div>
            )}

            <ul className="mt-3 grid grid-cols-7 gap-1">
                {weekPlan.days.map((day) => (
                    <DayCell
                        key={day.date}
                        day={day}
                        today={todayIso}
                        scaleKm={scaleKm}
                    />
                ))}
            </ul>
        </section>
    );
}

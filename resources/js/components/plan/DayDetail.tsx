import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowRightLeft,
    Ellipsis,
    RotateCcw,
    SkipForward,
} from 'lucide-react';
import { useState } from 'react';

import type { EditablePlanDay, MoveWarning, PlanDay } from '@/lib/plan';

import PacingSetter from '@/components/pacing/PacingSetter';
import PacingSplits from '@/components/pacing/PacingSplits';
import {
    AskedRanResult,
    ChangeRow,
    DeltaTag,
} from '@/components/plan/DeltaPair';
import QualityOverrideAction, {
    WhyLink,
} from '@/components/plan/QualityOverrideAction';
import SessionBarGraph from '@/components/plan/SessionBarGraph';
import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { formatDurationHMS } from '@/lib/pace';
import {
    dayStatusGlyph,
    deltaDirection,
    easedFromDelta,
    fallOffTiltWhy,
    fastFinishPaceLabel,
    judgedDayResult,
    paceEaseDelta,
    raceLongPaceLabel,
    ranHot,
    sessionHint,
    SESSION_TYPE_ICON,
    SESSION_TYPE_LABEL,
    sessionLabel,
    TIME_TRIAL_LABEL,
    UNAIMED_TRIAL_LABEL,
    STATUS_LABEL,
    STATUS_MEANING,
    targetLabel,
    workLabel,
    volumeAdjustedFrom,
    weekdayLabel,
} from '@/lib/plan';

/**
 * The whole day, for a rest day that was run anyway. Both halves are day
 * totals: mixing a summed distance with one run's clock would misreport it.
 */
function daySummary(day: PlanDay): string {
    const km = day.actual_km == null ? null : `${day.actual_km} km`;
    const seconds = day.activities.reduce<number | null>(
        (total, run) =>
            run.seconds == null ? total : (total ?? 0) + run.seconds,
        null,
    );
    const time = seconds == null ? null : formatDurationHMS(seconds);
    return [km, time].filter((part) => part !== null).join(' · ');
}

/**
 * One run's own distance and duration. Never the day's total paired with a
 * single run's clock — a 5 km and a 7 km session read as one impossible
 * 12 km in 55 minutes that way.
 */
function runSummary(run: PlanDay['activities'][number]): string {
    const time = run.seconds == null ? null : formatDurationHMS(run.seconds);
    return [`${run.km} km`, time].filter((part) => part !== null).join(' · ');
}

function RunList({ runs }: Readonly<{ runs: PlanDay['activities'] }>) {
    return (
        <div className="mt-3">
            <p className="text-eyebrow-micro text-text-2">
                {runs.length === 1 ? 'Run' : 'Runs'}
            </p>
            <ul className="mt-1 divide-y divide-border">
                {runs.map((run) => (
                    <li key={run.id}>
                        <Link
                            href={`/activities/${run.id}`}
                            aria-label={`view activity · ${run.started_at} · ${runSummary(run)}`}
                            className="pressable focus-ring flex items-center gap-3 py-2 text-sm text-foreground tabular-nums hover:text-horizon-ink"
                        >
                            <span className="w-12 flex-none">
                                {run.started_at}
                            </span>
                            <span className="flex-1">{run.km} km</span>
                            {run.seconds != null && (
                                <span>{formatDurationHMS(run.seconds)}</span>
                            )}
                            <Icon
                                icon={ArrowRight}
                                className="size-3.5 text-horizon-ink"
                                aria-hidden
                            />
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function complianceLabel(day: PlanDay): string {
    if (
        day.compliance_score != null &&
        day.compliance_score > 100 &&
        day.credited_km != null &&
        day.prescribed_km != null
    ) {
        if (day.actual_km !== null && day.actual_km !== day.credited_km) {
            return `${day.actual_km.toFixed(1)} km logged · ${day.credited_km.toFixed(1)} of ${day.prescribed_km.toFixed(1)} km counted · ${day.compliance_score}% distance`;
        }

        return `${day.credited_km.toFixed(1)} of ${day.prescribed_km.toFixed(1)} km · ${day.compliance_score}% distance`;
    }

    return `${day.compliance_score}%`;
}

export const DROPPED_WHY =
    "last week's easy runs went too hard, so this stays easy.";

type DroppedSession = NonNullable<PlanDay['dropped_from']>;

function droppedLabel(dropped: DroppedSession): string {
    if (dropped.time_trial) {
        return dropped.baseline ? UNAIMED_TRIAL_LABEL : TIME_TRIAL_LABEL;
    }

    return SESSION_TYPE_LABEL[dropped.session_type] ?? dropped.session_type;
}

export type PendingDrop = NonNullable<EditablePlanDay['pending_drop']>;

/** Why next week's day is already easy before Monday plans it so, and when its session can come back. */
function pendingDropWhy(drop: PendingDrop): string {
    return `${drop.why}, so monday's plan makes this an easy run. ${
        drop.blocker === null
            ? 'from monday you can bring it back here.'
            : `it can't come back: it's ${drop.blocker}.`
    }`;
}

export function dayChanges(
    day: PlanDay & { pending_drop?: PendingDrop | null },
) {
    const adjustedFrom = volumeAdjustedFrom(day);
    const trimmed = adjustedFrom !== null && adjustedFrom > day.distance_km;

    return {
        pendingDelta: day.pending_drop
            ? {
                  from: droppedLabel(day.pending_drop),
                  to: sessionLabel(day),
                  why: pendingDropWhy(day.pending_drop),
                  blocker: day.pending_drop.blocker,
              }
            : null,
        droppedDelta: day.dropped_from
            ? { from: droppedLabel(day.dropped_from), to: sessionLabel(day) }
            : null,
        budgetDelta: day.budget_change,
        hardDayDelta:
            day.hard_day_why === null
                ? null
                : { from: 'hard', to: 'easy', why: day.hard_day_why },
        sessionDelta: day.eased_from
            ? easedFromDelta(day.eased_from, day)
            : null,
        paceDelta: day.pace_eased_from
            ? paceEaseDelta(day.pace_eased_from, day)
            : null,
        weekFitDelta:
            adjustedFrom === null
                ? null
                : {
                      from: `${adjustedFrom}`,
                      to: `${day.distance_km}`,
                      direction: deltaDirection(adjustedFrom, day.distance_km),
                      tag: trimmed ? 'trimmed' : 'topped up',
                      why: trimmed ? 'ahead on the week' : 'making up the week',
                  },
    };
}

function dayPoint(day: PlanDay) {
    return {
        purpose: ['long', 'tempo', 'interval'].includes(day.session_type)
            ? day.purpose
            : null,
        doseWhy: day.hard_day_why === null ? day.prescription_why : null,
        tiltWhy: fallOffTiltWhy(day),
        hint: sessionHint(day),
    };
}

/**
 * Whether {@see DayDetail} would draw anything for this day. A rest day with
 * nothing logged, no note and no clamp has nothing to show; a future
 * day with a session type but no segments yet (no VDOT to size them) is the
 * same case. A changed day always has detail: the full old -> new pairs live
 * only there, never in the headline.
 */
export function hasDayDetail(day: EditablePlanDay): boolean {
    const {
        pendingDelta,
        droppedDelta,
        budgetDelta,
        hardDayDelta,
        sessionDelta,
        paceDelta,
        weekFitDelta,
    } = dayChanges(day);
    const { purpose, doseWhy, tiltWhy, hint } = dayPoint(day);
    const { move, skip, restore } = day.actions;

    return (
        day.segments.some((s) => (s.minutes ?? 0) > 0) ||
        pendingDelta !== null ||
        droppedDelta !== null ||
        budgetDelta !== null ||
        hardDayDelta !== null ||
        sessionDelta !== null ||
        paceDelta !== null ||
        weekFitDelta !== null ||
        Boolean(day.eased_from?.voice) ||
        Boolean(day.pace_eased_from?.voice) ||
        purpose !== null ||
        doseWhy !== null ||
        tiltWhy !== null ||
        hint !== null ||
        day.advice_note !== null ||
        day.made_up_on !== null ||
        Boolean(day.credit_note) ||
        Boolean(day.result_note) ||
        day.activities.length > 0 ||
        day.override !== null ||
        day.pacing !== null ||
        move ||
        skip ||
        restore
    );
}

/**
 * A day in one glance: its session, what it asked (and, once judged, what
 * was run), small change tags, and the verdict. Tags never carry the old
 * value or an arrow; those live in {@see DayDetail}'s labelled rows.
 */
export function DayHeadline({
    day,
}: Readonly<{ day: PlanDay & { pending_drop?: PendingDrop | null } }>) {
    const judged = judgedDayResult(day);
    const pace = judged === null ? targetLabel(day) : null;
    const isRest = day.session_type === 'rest';
    const {
        pendingDelta,
        budgetDelta,
        hardDayDelta,
        sessionDelta,
        paceDelta,
        weekFitDelta,
    } = dayChanges(day);
    // A day excused before it passes is still `planned` server-side until
    // plan:score-compliance runs the next morning; the headline says "skipped" now.
    let status: string = day.skipped ? 'skip' : day.status;
    const glyph = dayStatusGlyph(day);
    if (status === 'overreached' && ranHot(day)) {
        status = 'hot';
    }

    const tags = Array.from(
        new Set(
            [
                pendingDelta !== null ? 'from monday' : null,
                budgetDelta !== null ? 'budget full' : null,
                hardDayDelta !== null ? 'two hard days' : null,
                sessionDelta !== null || paceDelta !== null ? 'eased' : null,
                weekFitDelta?.tag ?? null,
            ].filter((tag): tag is string => tag !== null),
        ),
    );

    return (
        <span className="block min-w-0 flex-1">
            <span className="block text-sm font-semibold text-foreground">
                {sessionLabel(day)}
            </span>
            {!isRest && judged !== null && (
                <AskedRanResult
                    askedKm={judged.askedKm}
                    asked={judged.asked}
                    ranKm={judged.ranKm}
                    ran={judged.ran}
                />
            )}
            {!isRest && judged === null && (
                <span className="mt-0.5 block text-xs text-text-2">
                    {day.distance_km} km
                    {pace !== null && ` · ${pace}`}
                </span>
            )}
            {tags.length > 0 && (
                <span className="mt-0.5 flex flex-wrap gap-1.5">
                    {tags.map((tag) => (
                        <DeltaTag key={tag}>{tag}</DeltaTag>
                    ))}
                </span>
            )}
            {isRest && day.ran_anyway && (
                <span className="mt-0.5 block text-xs font-semibold text-leaf-ink">
                    ran anyway · {daySummary(day)}
                </span>
            )}
            {!isRest && STATUS_LABEL[status] && (
                <span
                    title={STATUS_MEANING[status]}
                    className="mt-1 flex items-center gap-1 text-label-micro text-text-2"
                >
                    {glyph !== null && (
                        <Icon icon={glyph} className="size-3" aria-hidden />
                    )}
                    {STATUS_LABEL[status]}
                    {day.compliance_score != null &&
                        ` · ${complianceLabel(day)}`}
                </span>
            )}
        </span>
    );
}

/**
 * Everything a day holds beyond its headline: the eased-value change rows,
 * what the session is for, the readiness step-down
 * beside the standing prescription, credit and heat notes, the segment
 * graph, a race or trial day's pacing, what was actually run and the Move, Skip and restore actions
 * `SessionEditRules` allows.
 */
export default function DayDetail({
    day,
    weekDays,
    onMove,
    onSkip,
    onUnskip,
}: Readonly<{
    day: EditablePlanDay;
    weekDays: PlanDay[];
    onMove: (toDate: string) => void;
    onSkip: () => void;
    onUnskip: () => void;
}>) {
    const [picking, setPicking] = useState(false);
    const [moreOpen, setMoreOpen] = useState(false);
    const [whyOpen, setWhyOpen] = useState(false);

    const {
        pendingDelta,
        droppedDelta,
        budgetDelta,
        hardDayDelta,
        sessionDelta,
        paceDelta,
        weekFitDelta,
    } = dayChanges(day);
    const changed =
        pendingDelta !== null ||
        droppedDelta !== null ||
        hardDayDelta !== null ||
        budgetDelta !== null ||
        sessionDelta !== null ||
        paceDelta !== null ||
        weekFitDelta !== null;
    const openKind =
        day.override !== null && day.override.state !== 'taken'
            ? day.override.kind
            : null;
    const linkedRow =
        openKind === 'weekly_drop' && droppedDelta
            ? 'dropped'
            : openKind === 'budget_drop' && budgetDelta
              ? 'budget'
              : openKind === 'hard_day_drop' && hardDayDelta
                ? 'hard_day'
                : null;
    const whyLink = (row: NonNullable<typeof linkedRow>) =>
        row === linkedRow && (
            <>
                {' '}
                <WhyLink
                    open={whyOpen}
                    onToggle={() => setWhyOpen((open) => !open)}
                />
            </>
        );
    const { purpose, doseWhy, tiltWhy, hint } = dayPoint(day);
    const { move: canMove, skip: canSkip, restore: canUnskip } = day.actions;
    const showsPoint =
        purpose !== null ||
        doseWhy !== null ||
        tiltWhy !== null ||
        hint !== null;

    return (
        <>
            {pendingDelta && (
                <>
                    <ChangeRow
                        label="type"
                        from={pendingDelta.from}
                        to={pendingDelta.to}
                        direction="neutral"
                        tag="from monday"
                    />
                    <p className="mt-1 text-xs text-text-2">
                        {pendingDelta.why}
                    </p>
                </>
            )}
            {droppedDelta && (
                <>
                    <ChangeRow
                        label="type"
                        from={droppedDelta.from}
                        to={droppedDelta.to}
                        direction="neutral"
                    />
                    <p className="mt-1 text-xs text-text-2">
                        {DROPPED_WHY}
                        {whyLink('dropped')}
                    </p>
                </>
            )}
            {budgetDelta && (
                <>
                    <ChangeRow
                        className={droppedDelta ? 'mt-2' : undefined}
                        label={budgetDelta.label}
                        from={budgetDelta.from}
                        to={budgetDelta.to}
                        direction="down"
                        tag="budget full"
                    />
                    <p className="mt-1 text-xs text-text-2">
                        {budgetDelta.why}
                        {whyLink('budget')}
                    </p>
                </>
            )}
            {hardDayDelta && (
                <>
                    <ChangeRow
                        label="work"
                        from={hardDayDelta.from}
                        to={hardDayDelta.to}
                        direction="down"
                        tag="two hard days"
                    />
                    <p className="mt-1 text-xs text-text-2">
                        {hardDayDelta.why}
                        {whyLink('hard_day')}
                    </p>
                </>
            )}
            {sessionDelta?.typeFrom != null && (
                <ChangeRow
                    className={
                        droppedDelta || hardDayDelta || budgetDelta
                            ? 'mt-2'
                            : undefined
                    }
                    label="type"
                    from={sessionDelta.typeFrom}
                    to={sessionDelta.typeTo}
                    direction="neutral"
                    tag="eased"
                />
            )}
            {sessionDelta?.distanceFrom != null && (
                <ChangeRow
                    className="mt-1.5"
                    label="km"
                    from={sessionDelta.distanceFrom}
                    to={sessionDelta.distanceTo}
                    direction={sessionDelta.direction}
                    tag="eased"
                />
            )}
            {day.eased_from?.voice && (
                <p className="mt-1 text-xs italic text-text-2">
                    {day.eased_from.voice}
                </p>
            )}
            {paceDelta && (
                <ChangeRow
                    className={
                        droppedDelta ||
                        hardDayDelta ||
                        budgetDelta ||
                        sessionDelta
                            ? 'mt-2'
                            : undefined
                    }
                    label="pace"
                    from={paceDelta.from}
                    to={paceDelta.to}
                    direction="neutral"
                    tag="eased"
                />
            )}
            {day.pace_eased_from?.voice && (
                <p className="mt-1 text-xs italic text-text-2">
                    {day.pace_eased_from.voice}
                </p>
            )}
            {weekFitDelta && (
                <ChangeRow
                    className={
                        droppedDelta ||
                        hardDayDelta ||
                        budgetDelta ||
                        sessionDelta ||
                        paceDelta
                            ? 'mt-2'
                            : undefined
                    }
                    label="km"
                    from={weekFitDelta.from}
                    to={weekFitDelta.to}
                    direction={weekFitDelta.direction}
                    tag={weekFitDelta.why}
                    quiet
                />
            )}
            {day.override && (
                <QualityOverrideAction
                    sessionId={day.id}
                    override={day.override}
                    whyOpen={linkedRow !== null ? whyOpen : undefined}
                />
            )}
            {showsPoint && (
                <div
                    className={cn(changed || day.override ? 'mt-3' : undefined)}
                >
                    <p className="text-eyebrow-micro text-text-2">The point</p>
                    {purpose && (
                        <p className="mt-1 text-xs leading-relaxed text-foreground">
                            {purpose}
                        </p>
                    )}
                    {hint && (
                        <p className="mt-1 text-xs leading-relaxed text-text-2">
                            {hint}
                        </p>
                    )}
                    {doseWhy && (
                        <p className="mt-1 text-xs italic text-text-2">
                            {doseWhy}
                        </p>
                    )}
                    {tiltWhy && (
                        <p className="mt-1 text-xs italic text-text-2">
                            {tiltWhy}
                        </p>
                    )}
                </div>
            )}
            {day.advice_note !== null && (
                <p className="mt-2 border-l-2 border-border-strong pl-3 text-xs italic text-text-2">
                    {day.advice_note}
                </p>
            )}
            {day.made_up_on !== null && (
                <p className="mt-2 text-xs italic text-text-2">
                    made up on {weekdayLabel(day.made_up_on)}
                </p>
            )}
            {day.credit_note && (
                <p className="mt-2 text-xs italic text-text-2">
                    {day.credit_note}
                </p>
            )}
            {day.result_note && (
                <p className="mt-2 text-xs italic text-text-2">
                    {day.result_note}
                </p>
            )}
            <SessionBarGraph
                segments={day.segments}
                workPaceLabel={
                    workLabel(day) ??
                    fastFinishPaceLabel(day) ??
                    raceLongPaceLabel(day)
                }
                closesAtGoalPace={day.closes_at_goal_pace}
            />
            {day.pacing && (
                <div className="mt-3">
                    <p className="text-eyebrow-micro text-text-2">Pacing</p>
                    {day.pacing.editable && day.pacing.by_position ? (
                        <PacingSetter
                            position={day.pacing.position}
                            byPosition={day.pacing.by_position}
                            url={`/plan/sessions/${day.id}/pacing`}
                            only={['weeks', 'flash']}
                            className="mt-2"
                        />
                    ) : (
                        <PacingSplits
                            position={day.pacing.position}
                            splits={day.pacing.splits}
                            className="mt-2"
                        />
                    )}
                </div>
            )}
            {day.activities.length > 0 && <RunList runs={day.activities} />}
            {(canMove || canSkip || canUnskip) && (
                <div className="mt-3">
                    {picking ? (
                        <>
                            <div className="grid grid-cols-7 gap-1.5">
                                {weekDays.map((target) => {
                                    const valid = day.move_targets.includes(
                                        target.date,
                                    );
                                    const swaps =
                                        valid && target.session_type !== 'rest';
                                    const swapIcon = swaps
                                        ? SESSION_TYPE_ICON[target.session_type]
                                        : undefined;
                                    const warned =
                                        valid &&
                                        target.date in day.move_warnings;
                                    return (
                                        <button
                                            key={target.date}
                                            type="button"
                                            disabled={!valid}
                                            title={
                                                valid
                                                    ? moveTargetLabel(
                                                          target,
                                                          swaps,
                                                          day.move_warnings[
                                                              target.date
                                                          ],
                                                      )
                                                    : undefined
                                            }
                                            onClick={() => {
                                                onMove(target.date);
                                                setPicking(false);
                                            }}
                                            className={cn(
                                                'pressable focus-ring flex aspect-square flex-col items-center justify-center gap-0.5 rounded-sm border text-xs font-semibold text-foreground',
                                                warned
                                                    ? 'border-citrus'
                                                    : 'border-border-strong',
                                                !valid && 'opacity-40',
                                            )}
                                        >
                                            {weekdayLabel(target.date)}
                                            {swapIcon && (
                                                <Icon
                                                    icon={swapIcon}
                                                    className="size-3 text-text-3"
                                                    aria-hidden
                                                />
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                            {Object.entries(day.move_warnings).map(
                                ([date, warning]) => (
                                    <p
                                        key={date}
                                        className="mt-1.5 text-label-micro text-citrus-ink"
                                    >
                                        {weekdayLabel(date).toLowerCase()} ·{' '}
                                        {besideLabel(warning)}
                                    </p>
                                ),
                            )}
                        </>
                    ) : (
                        <div className="flex flex-wrap items-center gap-3">
                            {(canMove || canSkip) && (
                                <button
                                    type="button"
                                    aria-label="more actions"
                                    aria-expanded={moreOpen}
                                    onClick={() => setMoreOpen((open) => !open)}
                                    className="pressable focus-ring grid size-7 place-items-center rounded-full border border-border text-text-2"
                                >
                                    <Icon
                                        icon={Ellipsis}
                                        className="size-4"
                                        aria-hidden
                                    />
                                </button>
                            )}
                            {canMove && moreOpen && (
                                <button
                                    type="button"
                                    onClick={() => setPicking(true)}
                                    className="pressable focus-ring flex items-center gap-1.5 text-label-micro text-horizon-ink"
                                >
                                    <Icon
                                        icon={ArrowRightLeft}
                                        className="size-3"
                                        aria-hidden
                                    />
                                    move
                                </button>
                            )}
                            {canSkip && moreOpen && (
                                <button
                                    type="button"
                                    onClick={onSkip}
                                    className="pressable focus-ring flex items-center gap-1.5 text-label-micro text-horizon-ink"
                                >
                                    <Icon
                                        icon={SkipForward}
                                        className="size-3"
                                        aria-hidden
                                    />
                                    skip
                                </button>
                            )}
                            {canUnskip && (
                                <div className="w-full">
                                    <button
                                        type="button"
                                        onClick={onUnskip}
                                        className="pressable focus-ring flex items-center gap-1.5 text-label-micro text-horizon-ink"
                                    >
                                        <Icon
                                            icon={RotateCcw}
                                            className="size-3"
                                            aria-hidden
                                        />
                                        restore
                                    </button>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}
        </>
    );
}

function besideLabel(warning: Readonly<MoveWarning>): string {
    return `beside ${weekdayLabel(warning.beside).toLowerCase()}'s ${SESSION_TYPE_LABEL[warning.session_type] ?? warning.session_type}`;
}

function moveTargetLabel(
    target: PlanDay,
    swaps: boolean,
    warning: Readonly<MoveWarning> | undefined,
): string {
    const action = swaps
        ? `swap with ${weekdayLabel(target.date).toLowerCase()}'s ${SESSION_TYPE_LABEL[target.session_type] ?? target.session_type}`
        : `move to ${weekdayLabel(target.date).toLowerCase()}`;

    return warning === undefined
        ? action
        : `${action}, ${besideLabel(warning)}`;
}

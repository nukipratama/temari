import { ChevronRight } from 'lucide-react';

import type { EditablePlanDay } from '@/lib/plan';

import {
    dayChanges,
    DROPPED_WHY,
    droppedLabel,
    pendingDropReason,
} from '@/components/plan/DayDetail';
import { DeltaPair } from '@/components/plan/DeltaPair';
import FoldRow from '@/components/plan/FoldRow';
import QualityOverrideAction from '@/components/plan/QualityOverrideAction';
import { Icon } from '@/components/ui/Icon';
import { listed, sessionLabel, weekdayLabel } from '@/lib/plan';

interface Change {
    from: string;
    to: string;
    why: string | null;
}

type ChangedDay = Change & { day: EditablePlanDay };

/** The day's leading change: a lost session first, then its type, its distance, its pace and its hard minutes. */
function changeOf(day: EditablePlanDay): Change | null {
    const {
        droppedDelta,
        budgetDelta,
        hardDayDelta,
        sessionDelta,
        paceDelta,
        weekFitDelta,
    } = dayChanges(day);
    const easedVoice = day.eased_from?.voice ?? null;

    if (day.pending_drop) {
        return {
            from: droppedLabel(day.pending_drop),
            to: sessionLabel(day),
            why: pendingDropReason(day.pending_drop, day.date),
        };
    }
    if (droppedDelta) {
        return { ...droppedDelta, why: DROPPED_WHY };
    }
    if (hardDayDelta) {
        return hardDayDelta;
    }
    if (sessionDelta?.typeFrom != null) {
        return {
            from: sessionDelta.typeFrom,
            to: sessionDelta.typeTo,
            why: easedVoice,
        };
    }
    if (sessionDelta?.distanceFrom != null) {
        return {
            from: sessionDelta.distanceFrom,
            to: `${sessionDelta.distanceTo} km`,
            why: easedVoice,
        };
    }
    if (budgetDelta) {
        return budgetDelta;
    }
    if (paceDelta) {
        return { ...paceDelta, why: day.pace_eased_from?.voice ?? null };
    }
    if (day.eased_from) {
        const session = sessionLabel(day);

        return { from: session, to: `lighter ${session}`, why: easedVoice };
    }

    return weekFitDelta
        ? {
              from: weekFitDelta.from,
              to: `${weekFitDelta.to} km`,
              why: `${weekFitDelta.tag}: ${weekFitDelta.why}.`,
          }
        : null;
}

/** "wed and sat, 5.2 → 4.3 km": the days, and the change itself when they all share it. */
function summary(changes: ChangedDay[]): string {
    const days = listed(
        changes.map(({ day }) => weekdayLabel(day.date).toLowerCase()),
    );
    const pairs = new Set(changes.map(({ from, to }) => `${from} → ${to}`));
    const canBringBack = changes.some(
        ({ day }) => day.override?.state === 'offered',
    );

    return [
        pairs.size === 1 ? `${days}, ${[...pairs].join('')}` : days,
        canBringBack ? 'can bring back' : null,
    ]
        .filter((part) => part !== null)
        .join(' · ');
}

/**
 * The week's plan changes as one line: how many days, and which. It opens to
 * each day's was → now, why, and its bring-back or the rule that keeps it.
 * Picking a day shows it in the hero.
 */
export default function WeekChanges({
    days,
    onSelect,
    className,
}: Readonly<{
    days: EditablePlanDay[];
    onSelect: (date: string) => void;
    className?: string;
}>) {
    const changes = days.flatMap((day): ChangedDay[] => {
        const change = changeOf(day);

        return change === null ? [] : [{ ...change, day }];
    });
    if (changes.length === 0) {
        return null;
    }

    return (
        <FoldRow
            title={`${changes.length} ${changes.length === 1 ? 'day' : 'days'} changed`}
            detail={summary(changes)}
            className={className}
        >
            <ul className="flex flex-col gap-4">
                {changes.map(({ day, from, to, why }) => (
                    <li key={day.date}>
                        <button
                            type="button"
                            onClick={() => onSelect(day.date)}
                            className="type-body pressable focus-ring hit-area flex w-full items-center gap-2 rounded-xs text-left"
                        >
                            <span className="w-9 flex-none font-bold">
                                {weekdayLabel(day.date).toLowerCase()}
                            </span>
                            <span className="min-w-0 flex-1">
                                <DeltaPair
                                    from={from}
                                    to={to}
                                    direction="neutral"
                                />
                            </span>
                            <Icon
                                icon={ChevronRight}
                                className="size-4 flex-none text-text-2"
                                aria-hidden
                            />
                        </button>
                        {why !== null && !day.override && (
                            <p className="type-label mt-1 text-text-2">{why}</p>
                        )}
                        {day.override && (
                            <QualityOverrideAction
                                sessionId={day.id}
                                override={day.override}
                                whyOpen
                            />
                        )}
                    </li>
                ))}
            </ul>
        </FoldRow>
    );
}

import { Lock } from 'lucide-react';

import type { PlanDay } from '@/lib/plan';

import { dayChanges, type PendingDrop } from '@/components/plan/DayDetail';
import { DeltaPair } from '@/components/plan/DeltaPair';
import { Icon } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import { weekdayLabel } from '@/lib/plan';

type ChangedDay = PlanDay & { pending_drop?: PendingDrop | null };

type WeekChange = {
    date: string;
    from: string;
    to: string;
    state: string | null;
    locked: boolean;
};

function pendingChangeOf(day: ChangedDay): WeekChange | null {
    const { pendingDelta } = dayChanges(day);

    return pendingDelta === null
        ? null
        : {
              date: day.date,
              from: pendingDelta.from,
              to: pendingDelta.to,
              state:
                  pendingDelta.blocker === null
                      ? 'can bring back from monday'
                      : `can't bring back: ${pendingDelta.blocker}`,
              locked: pendingDelta.blocker !== null,
          };
}

function changeOf(day: ChangedDay): WeekChange | null {
    const {
        droppedDelta,
        budgetDelta,
        hardDayDelta,
        sessionDelta,
        paceDelta,
        weekFitDelta,
    } = dayChanges(day);
    const pair =
        droppedDelta ??
        hardDayDelta ??
        (sessionDelta?.typeFrom != null
            ? { from: sessionDelta.typeFrom, to: sessionDelta.typeTo }
            : null) ??
        (sessionDelta?.distanceFrom != null
            ? {
                  from: sessionDelta.distanceFrom,
                  to: `${sessionDelta.distanceTo} km`,
              }
            : null) ??
        (budgetDelta ? { from: budgetDelta.from, to: budgetDelta.to } : null) ??
        paceDelta ??
        (weekFitDelta
            ? { from: weekFitDelta.from, to: `${weekFitDelta.to} km` }
            : null);
    if (pair === null) {
        return null;
    }

    const override = day.override;
    return {
        date: day.date,
        ...pair,
        state:
            override?.state === 'offered'
                ? 'can bring back'
                : override?.state === 'locked'
                  ? `can't bring back: ${override.blocker}`
                  : override?.state === 'taken'
                    ? 'brought back'
                    : null,
        locked: override?.state === 'locked',
    };
}

function ChangeList({
    eyebrow,
    changes,
    onSelect,
}: Readonly<{
    eyebrow: string;
    changes: WeekChange[];
    onSelect: (date: string) => void;
}>) {
    if (changes.length === 0) {
        return null;
    }

    return (
        <div>
            <p className="text-eyebrow-micro text-text-2">{eyebrow}</p>
            <ul className="mt-1 divide-y divide-border">
                {changes.map((change) => (
                    <li key={change.date}>
                        <button
                            type="button"
                            onClick={() => onSelect(change.date)}
                            className="pressable focus-ring flex w-full items-baseline gap-x-2 py-1.5 text-left text-xs"
                        >
                            <span className="w-8 flex-none text-label-micro text-text-2">
                                {weekdayLabel(change.date).toLowerCase()}
                            </span>
                            <span className="min-w-0 flex-1">
                                <DeltaPair
                                    from={change.from}
                                    to={change.to}
                                    direction="neutral"
                                />
                                {change.state !== null && (
                                    <span
                                        className={cn(
                                            'mt-0.5 block text-text-2',
                                            change.state.startsWith(
                                                'can bring back',
                                            ) && 'text-horizon-ink',
                                        )}
                                    >
                                        {change.locked && (
                                            <Icon
                                                icon={Lock}
                                                className="mr-1 inline size-3 align-[-1px]"
                                                aria-hidden
                                            />
                                        )}
                                        {change.state}
                                    </span>
                                )}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * Every day the plan changed this week, in one list: was → now, and whether it
 * can be brought back or which rule keeps it. Next week's day that Monday
 * drops gets its own list. Picking a row opens that day.
 */
export default function WeekChanges({
    days,
    onSelect,
}: Readonly<{ days: ChangedDay[]; onSelect: (date: string) => void }>) {
    const pending = days
        .map(pendingChangeOf)
        .filter((change): change is WeekChange => change !== null);
    const changes = days
        .map(changeOf)
        .filter((change): change is WeekChange => change !== null);

    return (
        <>
            <ChangeList
                eyebrow="Changes monday"
                changes={pending}
                onSelect={onSelect}
            />
            <ChangeList
                eyebrow="Changed this week"
                changes={changes}
                onSelect={onSelect}
            />
        </>
    );
}

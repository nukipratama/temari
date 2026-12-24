import {
    ArrowRightLeft,
    RotateCcw,
    SkipForward,
    TriangleAlert,
} from 'lucide-react';
import { type ReactNode, useId, useState } from 'react';

import type { EditablePlanDay, MoveWarning, PlanDay } from '@/lib/plan';

import { OverrideButton } from '@/components/plan/QualityOverrideAction';
import { Icon, type IconComponent } from '@/components/ui/Icon';
import { cn } from '@/lib/cn';
import {
    SESSION_TYPE_ICON,
    SESSION_TYPE_LABEL,
    weekdayLabel,
} from '@/lib/plan';

function ActionPill({
    icon,
    label,
    onClick,
    ...expansion
}: Readonly<{
    icon: IconComponent;
    label: string;
    onClick: () => void;
    'aria-expanded'?: boolean;
    'aria-controls'?: string;
}>) {
    return (
        <button
            type="button"
            onClick={onClick}
            {...expansion}
            className="type-label pressable focus-ring-on-sky hit-area inline-flex min-h-9 items-center gap-1.5 rounded-full border-[1.5px] border-current px-3.5"
        >
            <Icon icon={icon} className="size-3.5" aria-hidden />
            {label}
        </button>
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

function MovePicker({
    id,
    day,
    weekDays,
    onPick,
}: Readonly<{
    id: string;
    day: EditablePlanDay;
    weekDays: PlanDay[];
    onPick: (toDate: string) => void;
}>) {
    return (
        <div id={id}>
            <div className="grid max-w-md grid-cols-7 gap-1.5">
                {weekDays.map((target) => {
                    const valid = day.move_targets.includes(target.date);
                    const swaps = valid && target.session_type !== 'rest';
                    const swapIcon = swaps
                        ? SESSION_TYPE_ICON[target.session_type]
                        : undefined;
                    const warning = valid
                        ? day.move_warnings[target.date]
                        : undefined;

                    return (
                        <button
                            key={target.date}
                            type="button"
                            disabled={!valid}
                            title={
                                valid
                                    ? moveTargetLabel(target, swaps, warning)
                                    : undefined
                            }
                            onClick={() => onPick(target.date)}
                            className={cn(
                                'type-label pressable focus-ring-on-sky flex aspect-square min-w-0 flex-col items-center justify-center gap-0.5 rounded-sm border-[1.5px] border-current',
                                warning !== undefined && 'border-dashed',
                                !valid && 'opacity-40',
                            )}
                        >
                            {weekdayLabel(target.date)}
                            {swapIcon && (
                                <Icon
                                    icon={swapIcon}
                                    className="size-3"
                                    aria-hidden
                                />
                            )}
                        </button>
                    );
                })}
            </div>
            {Object.entries(day.move_warnings).map(([date, warning]) => (
                <p
                    key={date}
                    className="type-label mt-1.5 flex items-center gap-1.5"
                >
                    <Icon
                        icon={TriangleAlert}
                        className="size-3.5 flex-none"
                        aria-hidden
                    />
                    {weekdayLabel(date).toLowerCase()} · {besideLabel(warning)}
                </p>
            ))}
        </div>
    );
}

/** The edits a day still takes, one tap each, in the day's own block. */
export default function DayActions({
    day,
    weekDays,
    onMove,
    onSkip,
    onUnskip,
    children,
}: Readonly<{
    day: EditablePlanDay;
    weekDays: PlanDay[];
    onMove: (toDate: string) => void;
    onSkip: () => void;
    onUnskip: () => void;
    /** What stands at the row's end, such as the toggle for the full session. */
    children?: ReactNode;
}>) {
    const [picking, setPicking] = useState(false);
    const pickerId = useId();
    const { move, skip, restore } = day.actions;

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-2">
                {day.override && (
                    <OverrideButton
                        sessionId={day.id}
                        override={day.override}
                    />
                )}
                {restore && (
                    <ActionPill
                        icon={RotateCcw}
                        label="restore"
                        onClick={onUnskip}
                    />
                )}
                {move && (
                    <ActionPill
                        icon={ArrowRightLeft}
                        label="move"
                        aria-expanded={picking}
                        aria-controls={pickerId}
                        onClick={() => setPicking((was) => !was)}
                    />
                )}
                {skip && (
                    <ActionPill
                        icon={SkipForward}
                        label="skip"
                        onClick={onSkip}
                    />
                )}
                {children && <span className="ml-auto">{children}</span>}
            </div>
            {move && picking && (
                <MovePicker
                    id={pickerId}
                    day={day}
                    weekDays={weekDays}
                    onPick={(toDate) => {
                        onMove(toDate);
                        setPicking(false);
                    }}
                />
            )}
        </div>
    );
}

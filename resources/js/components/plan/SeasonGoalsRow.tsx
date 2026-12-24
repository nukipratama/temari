import { Check } from 'lucide-react';

import FoldRow from '@/components/plan/FoldRow';
import { Icon } from '@/components/ui/Icon';

export interface SeasonGoal {
    id: number;
    title: string;
    current: number;
    target: number;
    unit: string;
    is_completed: boolean;
}

function percentDone(goal: SeasonGoal): number {
    return goal.is_completed
        ? 100
        : Math.min(99, Math.floor((goal.current / goal.target) * 100 + 1e-6));
}

function closestToDone(goals: SeasonGoal[]): SeasonGoal | null {
    return goals
        .filter((goal) => !goal.is_completed)
        .reduce<SeasonGoal | null>(
            (closest, goal) =>
                closest === null ||
                goal.current / goal.target > closest.current / closest.target
                    ? goal
                    : closest,
            null,
        );
}

function amount(value: number): string {
    return String(Math.floor(value * 10 + 1e-6) / 10);
}

function GoalLine({ goal }: Readonly<{ goal: SeasonGoal }>) {
    return (
        <li>
            <div className="type-label flex items-baseline justify-between gap-3">
                <span className="min-w-0 text-text-2 lowercase">
                    {goal.title}
                </span>
                <span className="inline-flex flex-none items-center gap-1.5 tabular-nums">
                    <span>
                        <strong>{amount(goal.current)}</strong>{' '}
                        <span className="text-text-2">
                            / {amount(goal.target)} {goal.unit}
                        </span>
                    </span>
                    {goal.is_completed && (
                        <Icon
                            icon={Check}
                            className="size-4 text-horizon-ink"
                            aria-label="met"
                        />
                    )}
                </span>
            </div>
            <div
                aria-hidden
                className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-border-strong"
            >
                <div
                    className="h-full rounded-full bg-foreground"
                    style={{ width: `${percentDone(goal)}%` }}
                />
            </div>
        </li>
    );
}

/**
 * The season goal closest to done and how far it is, or that every one is met;
 * a tap opens all of them. A season without goals draws nothing.
 */
export default function SeasonGoalsRow({
    goals,
}: Readonly<{ goals: SeasonGoal[] }>) {
    if (goals.length === 0) {
        return null;
    }

    const named = closestToDone(goals);

    return (
        <FoldRow
            className="mt-3 border-t border-border pt-2"
            title="season goals"
            detail={
                named ? (
                    <span className="lowercase">{named.title}</span>
                ) : (
                    'every one met'
                )
            }
            aside={
                <span className="tabular-nums">
                    <span className="type-body font-bold text-foreground">
                        {named ? percentDone(named) : goals.length}
                    </span>
                    {named ? '%' : ` / ${goals.length}`}
                </span>
            }
        >
            <ul className="flex flex-col gap-4">
                {goals.map((goal) => (
                    <GoalLine key={goal.id} goal={goal} />
                ))}
            </ul>
        </FoldRow>
    );
}

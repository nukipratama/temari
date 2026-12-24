import type { ReactNode } from 'react';

import { DayCell, DayRow } from '@/components/onboarding/DayPicker';
import IconChoiceCard from '@/components/onboarding/IconChoiceCard';
import { EXPERIENCE_OPTIONS } from '@/components/onboarding/options';
import SessionsDial from '@/components/onboarding/SessionsDial';
import { cn } from '@/lib/cn';
import {
    longRunProblem,
    runDaysProblem,
    type TrainingPreferences,
} from '@/lib/settingsDraft';

const SESSIONS_OPTIONS = [2, 3, 4, 5, 6] as const;

const DAY_OPTIONS = [
    { offset: 0, label: 'Mon', name: 'Monday' },
    { offset: 1, label: 'Tue', name: 'Tuesday' },
    { offset: 2, label: 'Wed', name: 'Wednesday' },
    { offset: 3, label: 'Thu', name: 'Thursday' },
    { offset: 4, label: 'Fri', name: 'Friday' },
    { offset: 5, label: 'Sat', name: 'Saturday' },
    { offset: 6, label: 'Sun', name: 'Sunday' },
] as const;

/** The row's one line: how often, and the long run's day. */
export function trainingSummary(training: TrainingPreferences): string {
    const longRun = DAY_OPTIONS.find(
        (day) => day.offset === training.long_run_day,
    );
    const parts = [
        training.sessions_per_week === null
            ? 'temari picks your days'
            : `${training.sessions_per_week}x a week`,
        ...(longRun ? [`long run ${longRun.name}`] : []),
    ];

    return parts.join(' · ');
}

/** Built from the same three controls Onboarding asks with. */
export default function TrainingPreferencesCard({
    value,
    onChange,
}: Readonly<{
    value: TrainingPreferences;
    onChange: (value: TrainingPreferences) => void;
}>) {
    const runDays = value.run_days ?? [];
    const problem = runDaysProblem(value);
    const longRunMissing = problem === null ? longRunProblem(value) : null;

    const toggleRunDay = (offset: number) => {
        const dropped = runDays.includes(offset);
        onChange({
            ...value,
            run_days: dropped
                ? runDays.filter((day) => day !== offset)
                : [...runDays, offset].toSorted((a, b) => a - b),
            long_run_day:
                dropped && value.long_run_day === offset
                    ? null
                    : value.long_run_day,
        });
    };

    return (
        <div className="flex flex-col gap-6">
            <FieldGroup label="how many times a week">
                <SessionsDial
                    options={SESSIONS_OPTIONS}
                    value={value.sessions_per_week}
                    onChange={(sessions) =>
                        onChange({ ...value, sessions_per_week: sessions })
                    }
                />
            </FieldGroup>

            <FieldGroup label="which days">
                <DayRow
                    items={DAY_OPTIONS.map((day) => {
                        const active = runDays.includes(day.offset);

                        return (
                            <DayCell
                                key={day.offset}
                                label={day.label}
                                active={active}
                                disabled={
                                    !active &&
                                    (value.sessions_per_week === null ||
                                        runDays.length >=
                                            value.sessions_per_week)
                                }
                                onClick={() => toggleRunDay(day.offset)}
                            />
                        );
                    })}
                />
                <p
                    className={cn(
                        'type-label mt-2',
                        problem === null ? 'text-text-2' : 'text-ember-ink',
                    )}
                >
                    {problem ?? daysHint(value)}
                </p>
            </FieldGroup>

            {runDays.length > 0 && (
                <FieldGroup label="which one's the long run?">
                    <DayRow
                        items={DAY_OPTIONS.map((day) =>
                            runDays.includes(day.offset) ? (
                                <DayCell
                                    key={day.offset}
                                    label={day.label}
                                    active
                                    flagCandidate={
                                        value.long_run_day !== day.offset
                                    }
                                    longRun={value.long_run_day === day.offset}
                                    onClick={() =>
                                        onChange({
                                            ...value,
                                            long_run_day: day.offset,
                                        })
                                    }
                                />
                            ) : (
                                <div
                                    key={day.offset}
                                    className="w-8"
                                    aria-hidden
                                />
                            ),
                        )}
                    />
                    {longRunMissing !== null && (
                        <p className="type-label mt-2 text-ember-ink">
                            {longRunMissing}
                        </p>
                    )}
                </FieldGroup>
            )}

            <FieldGroup label="your running so far">
                <p className="type-label mb-2 text-text-2">
                    only sets your first weeks, then your runs take over.
                </p>
                <div className="flex flex-col gap-1.5">
                    {EXPERIENCE_OPTIONS.map((option) => (
                        <IconChoiceCard
                            key={option.value}
                            icon={option.icon}
                            label={option.label}
                            description={option.description}
                            active={value.experience_level === option.value}
                            onClick={() =>
                                onChange({
                                    ...value,
                                    experience_level:
                                        value.experience_level === option.value
                                            ? null
                                            : option.value,
                                })
                            }
                        />
                    ))}
                </div>
            </FieldGroup>
        </div>
    );
}

function daysHint(training: TrainingPreferences): string {
    if (training.sessions_per_week === null) {
        return 'pick how many times a week first.';
    }

    return training.run_days?.length
        ? "sessions you've moved, skipped or already run stay put."
        : `pick ${training.sessions_per_week}, or leave them empty and temari picks.`;
}

function FieldGroup({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <section>
            <h4 className="type-label mb-2 text-text-2">{label}</h4>
            {children}
        </section>
    );
}

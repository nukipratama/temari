import type { Dispatch, ReactNode } from 'react';

import type {
    OnboardingAction,
    OnboardingDraft,
} from '@/hooks/useOnboardingDraft';

import { DayCell, DayRow } from '@/components/onboarding/DayPicker';
import IconChoiceCard from '@/components/onboarding/IconChoiceCard';
import SessionsDial from '@/components/onboarding/SessionsDial';
import { Card } from '@/components/ui/card';
import PageHero from '@/components/ui/PageHero';
import PillButton from '@/components/ui/PillButton';
import { revealDelay } from '@/lib/styles';

import BackButton from './BackButton';
import { EXPERIENCE_OPTIONS } from './options';

const EXPERIENCE_NOTE = 'only sets your first weeks, then your runs take over.';

const SESSIONS_OPTIONS = [2, 3, 4, 5, 6] as const;

const DAY_OPTIONS = [
    { offset: 0, label: 'Mon' },
    { offset: 1, label: 'Tue' },
    { offset: 2, label: 'Wed' },
    { offset: 3, label: 'Thu' },
    { offset: 4, label: 'Fri' },
    { offset: 5, label: 'Sat' },
    { offset: 6, label: 'Sun' },
] as const;

export default function PreferencesStep({
    draft,
    dispatch,
}: Readonly<{
    draft: OnboardingDraft;
    dispatch: Dispatch<OnboardingAction>;
}>) {
    const { subIndex, experienceLevel, sessionsPerWeek } = draft;
    const { runDays, longRunDay } = draft;

    return (
        <div key={`preferences-${subIndex}`} className="reveal">
            <div className="mb-5 flex h-11 items-center justify-between">
                <BackButton
                    onClick={() => dispatch({ type: 'goBackFromPreferences' })}
                />
                <PillButton
                    tone="ghost"
                    onClick={() => dispatch({ type: 'skipPreferences' })}
                >
                    skip for now
                </PillButton>
            </div>

            {subIndex === 0 && (
                <PreferenceQuestion
                    heading={<>how would you describe where you&rsquo;re at?</>}
                    note={EXPERIENCE_NOTE}
                >
                    <Card className="flex flex-col gap-2">
                        {EXPERIENCE_OPTIONS.map((option, index) => (
                            <div
                                key={option.value}
                                className="reveal"
                                style={revealDelay(index)}
                            >
                                <IconChoiceCard
                                    icon={option.icon}
                                    label={option.label}
                                    description={option.description}
                                    active={experienceLevel === option.value}
                                    onClick={() =>
                                        dispatch({
                                            type: 'chooseExperience',
                                            value: option.value,
                                        })
                                    }
                                />
                            </div>
                        ))}
                    </Card>
                    <SkipQuestionLink
                        onClick={() =>
                            dispatch({ type: 'skipQuestion', subIndex: 1 })
                        }
                    />
                </PreferenceQuestion>
            )}

            {subIndex === 1 && (
                <PreferenceQuestion heading="how many days a week can you realistically show up?">
                    <Card className="reveal flex justify-center">
                        <SessionsDial
                            options={SESSIONS_OPTIONS}
                            value={sessionsPerWeek}
                            onChange={(value) =>
                                dispatch({ type: 'chooseSessions', value })
                            }
                        />
                    </Card>
                    <SkipQuestionLink
                        onClick={() => dispatch({ type: 'skipSessions' })}
                    />
                </PreferenceQuestion>
            )}

            {subIndex === 2 && sessionsPerWeek !== null && (
                <div>
                    <PageHero size="quote-lg" italic>
                        which days do you usually run?
                    </PageHero>
                    <p className="type-body mt-2 mb-5 text-text-2">
                        pick {sessionsPerWeek} &middot; {runDays.length} of{' '}
                        {sessionsPerWeek} selected.
                    </p>

                    <Card>
                        <DayRow
                            items={DAY_OPTIONS.map((day) => {
                                const active = runDays.includes(day.offset);
                                const disabled =
                                    !active &&
                                    runDays.length >= sessionsPerWeek;
                                return (
                                    <DayCell
                                        key={day.offset}
                                        label={day.label}
                                        active={active}
                                        disabled={disabled}
                                        onClick={() =>
                                            dispatch({
                                                type: 'toggleRunDay',
                                                offset: day.offset,
                                            })
                                        }
                                    />
                                );
                            })}
                        />

                        {runDays.length === sessionsPerWeek && (
                            <div className="mt-6">
                                <h2 className="type-label mb-2 text-text-2">
                                    which one&rsquo;s your long run?
                                </h2>
                                <DayRow
                                    items={DAY_OPTIONS.map((day) =>
                                        runDays.includes(day.offset) ? (
                                            <DayCell
                                                key={day.offset}
                                                label={day.label}
                                                active
                                                longRun={
                                                    longRunDay === day.offset
                                                }
                                                flagCandidate
                                                onClick={() =>
                                                    dispatch({
                                                        type: 'setLongRunDay',
                                                        offset: day.offset,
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
                                <PillButton
                                    tone="horizon"
                                    disabled={longRunDay === null}
                                    onClick={() =>
                                        dispatch({
                                            type: 'goTo',
                                            step: 'goal',
                                        })
                                    }
                                    className="mt-4 w-full justify-center"
                                >
                                    continue
                                </PillButton>
                            </div>
                        )}
                    </Card>

                    <SkipQuestionLink
                        onClick={() => dispatch({ type: 'skipDays' })}
                    />
                </div>
            )}
        </div>
    );
}

/** One preferences sub-question: heading, options, then the skip link. */
function PreferenceQuestion({
    heading,
    note,
    children,
}: Readonly<{ heading: ReactNode; note?: string; children: ReactNode }>) {
    return (
        <div>
            <PageHero size="quote-lg" italic>
                {heading}
            </PageHero>
            <p className="type-body mt-2 mb-5 text-text-2">
                {note && `${note} `}you can change this anytime in settings.
            </p>
            {children}
        </div>
    );
}

function SkipQuestionLink({ onClick }: Readonly<{ onClick: () => void }>) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="type-label focus-ring pressable mt-4 text-text-2 underline-offset-2 hover:text-foreground hover:underline"
        >
            skip this
        </button>
    );
}

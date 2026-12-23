import { Link, router } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useState } from 'react';

import type {
    LongestRunShortfall,
    PlanRaceCard as PlanRaceCardPayload,
    RaceOutcomeCandidate,
} from '@/types/inertia';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import Skeleton from '@/components/ui/Skeleton';
import { useDemoGuard } from '@/hooks/useDemoGuard';
import {
    formatKm,
    formatNaiveMonthDayId,
    formatPace,
    formatRaceTime,
} from '@/lib/pace';
import {
    RACE_DEMO_BLOCKED,
    raceDistanceLabel,
    raceKmLabel,
} from '@/lib/raceGoal';
import { pillButtonVariants } from '@/lib/variants';

function countdown(card: PlanRaceCardPayload): string {
    const days = card.days_to_race ?? 0;

    if (days === 0) {
        return 'today';
    }

    return days === 1 ? 'tomorrow' : `${days} days`;
}

function goalPace(card: PlanRaceCardPayload): string {
    return `${formatPace(card.goal_time_sec / (card.distance_m / 1000))}/km`;
}

/** Whether the race still has something to say: it is ahead, or its result is open. */
export function leadsWithRace(
    card: PlanRaceCardPayload | null,
): card is PlanRaceCardPayload {
    return card !== null && card.state !== 'result_recorded';
}

function ResultPending({
    card,
    candidate,
}: Readonly<{
    card: PlanRaceCardPayload;
    candidate: RaceOutcomeCandidate | null | undefined;
}>) {
    const [processing, setProcessing] = useState(false);
    const {
        open: demoBlocked,
        setOpen: setDemoBlocked,
        guard,
    } = useDemoGuard();

    const post = (payload: Record<string, number | string>) => {
        guard(() =>
            router.post(`/race/${card.race_id}/outcome`, payload, {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            }),
        );
    };

    const pickLabel = candidate ? 'pick another' : 'pick a run';

    return (
        <section aria-label="race result">
            <h2 className="type-title">
                {candidate === null ? 'how did it go?' : 'is this your race?'}
            </h2>
            <p className="type-label mt-1 text-text-2">
                {[card.name, formatNaiveMonthDayId(card.race_date)]
                    .filter((part) => part !== null)
                    .join(' · ')}
            </p>
            {candidate === undefined ? (
                <Skeleton className="mt-2 h-4 w-48" />
            ) : (
                <>
                    {candidate && (
                        <p className="type-body mt-1">
                            {`${candidate.name ?? 'run'} · ${formatKm(candidate.distance_m, 1)} km · ${formatRaceTime(candidate.elapsed_time_sec)}`}
                        </p>
                    )}
                    <div className="mt-3 flex flex-wrap gap-2">
                        {candidate && (
                            <PillButton
                                tone="horizon"
                                size="xs"
                                disabled={processing}
                                onClick={() =>
                                    post({
                                        outcome: 'confirmed',
                                        activity_id: candidate.activity_id,
                                    })
                                }
                            >
                                yes
                            </PillButton>
                        )}
                        <Link
                            href="/race"
                            className={pillButtonVariants({
                                tone: 'muted',
                                size: 'xs',
                            })}
                        >
                            {pickLabel}
                        </Link>
                        <PillButton
                            tone="ghost"
                            size="xs"
                            disabled={processing}
                            onClick={() => post({ outcome: 'did_not_run' })}
                        >
                            didn&apos;t run
                        </PillButton>
                    </div>
                </>
            )}
            <DemoBlockedModal
                open={demoBlocked}
                onClose={() => setDemoBlocked(false)}
                {...RACE_DEMO_BLOCKED}
            />
        </section>
    );
}

/**
 * The goal race as its own block: its name, the days left and the goal, linking
 * to the race; or, once it has passed, the run to confirm as its result. A
 * recorded result belongs to the season card.
 */
export default function PlanRaceCard({
    card,
    supportedTimeSec,
    candidate,
    longestRun,
}: Readonly<{
    card: PlanRaceCardPayload | null;
    /** Deferred: undefined until it loads. */
    supportedTimeSec?: number | null;
    /** Deferred: undefined until it loads. */
    candidate?: RaceOutcomeCandidate | null;
    /** Deferred: undefined until it loads, null when the longest run gets far enough. */
    longestRun?: LongestRunShortfall | null;
}>) {
    if (!leadsWithRace(card)) {
        return null;
    }
    if (card.state === 'result_pending') {
        return <ResultPending card={card} candidate={candidate} />;
    }

    const isAhead = card.state === 'ahead';
    const distance = raceDistanceLabel(card.distance_m);

    return (
        <Link
            href="/race"
            className="pressable focus-ring block rounded-xs text-foreground"
        >
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="type-title min-w-0 break-words">
                    {card.name ?? distance}
                </h2>
                <span className="type-label inline-flex flex-none items-center gap-1">
                    {countdown(card)}
                    <Icon
                        icon={ChevronRight}
                        className="size-4 text-text-2"
                        aria-hidden
                    />
                </span>
            </div>
            <p className="type-label mt-1 text-text-2">
                {[
                    formatNaiveMonthDayId(card.race_date),
                    card.name === null ? null : distance,
                    `goal ${formatRaceTime(card.goal_time_sec)}`,
                    isAhead ? null : goalPace(card),
                    isAhead && supportedTimeSec != null
                        ? `supported ${formatRaceTime(supportedTimeSec)}`
                        : null,
                ]
                    .filter((part) => part !== null)
                    .join(' · ')}
            </p>
            {isAhead && longestRun && (
                <p className="type-label mt-1.5 text-text-2">
                    {longestRun.tapering
                        ? `your longest run going in is ${longestRun.km} km of the ${raceKmLabel(card.distance_m)}.`
                        : `your long run gets to ${longestRun.km} km of the ${raceKmLabel(card.distance_m)} before race day.`}
                </p>
            )}
        </Link>
    );
}

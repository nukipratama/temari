import type {
    RaceAmbition,
    RaceAmbitionState,
    RaceSupport,
} from '@/types/inertia';

import {
    formatDurationHMS,
    formatNaiveIdDate,
    formatNaiveMonthDayId,
    formatPace,
    isoDateLocal,
} from '@/lib/pace';
import { MAX_GOAL_TIME_SEC, MIN_GOAL_TIME_SEC } from '@/types/generated';

export { MAX_GOAL_TIME_SEC, MIN_GOAL_TIME_SEC };

// A pace floor a touch below current world-record pace (~2:31-2:51/km
// depending on distance) - not personalized to the athlete, just a sanity
// check that the numbers are physically plausible for anyone.
const IMPOSSIBLE_PACE_SEC_PER_KM = 155;

// How much faster than the athlete's own best-case (low_sec) projection
// counts as significantly more ambitious than their data supports - not
// impossible, just a real stretch worth a gut check.
export const PERSONALIZED_STRETCH_RATIO = 0.9;

/** Earliest race day the server accepts (`after:today`): the day after the server's `today`. */
export function earliestRaceDate(today: string): string {
    const date = new Date(`${today}T00:00:00`);
    date.setDate(date.getDate() + 1);

    return isoDateLocal(date);
}

/** Null when the goal time is submittable, otherwise the reason it is not. */
export function goalTimeError(goalTimeSec: number): string | null {
    if (goalTimeSec < MIN_GOAL_TIME_SEC) {
        return 'goal time has to be at least 5 minutes.';
    }
    if (goalTimeSec > MAX_GOAL_TIME_SEC) {
        return 'goal time has to be under 72 hours.';
    }

    return null;
}

/**
 * Null unless the goal implies a pace quicker than anyone could plausibly
 * run. Not gated on `goalTimeError` - a physically implausible pace can fall
 * well inside the server's raw min/max bounds.
 */
export function impossiblePaceWarning(
    distanceKm: number,
    goalTimeSec: number,
): string | null {
    if (distanceKm <= 0 || goalTimeSec <= 0) {
        return null;
    }
    const paceSecPerKm = goalTimeSec / distanceKm;
    if (paceSecPerKm >= IMPOSSIBLE_PACE_SEC_PER_KM) {
        return null;
    }

    return `that's ${formatPace(paceSecPerKm)}/km, quicker than world-record pace for most distances. worth double-checking, but you can still save it.`;
}

/**
 * Null unless the goal is well ahead of the athlete's own projected range -
 * only meaningful when `projection` was actually computed for this exact
 * distance, since a fresh projection can't be derived client-side for an
 * arbitrary custom distance.
 */
export function ambitiousGoalWarning(
    distanceKm: number,
    goalTimeSec: number,
    projection: {
        distanceKm: number;
        lowSec: number;
        highSec: number;
    } | null,
): string | null {
    if (projection == null || goalTimeSec <= 0) {
        return null;
    }
    if (Math.abs(distanceKm - projection.distanceKm) >= 0.01) {
        return null;
    }
    if (goalTimeSec >= projection.lowSec * PERSONALIZED_STRETCH_RATIO) {
        return null;
    }

    return `that's well ahead of your own projected range (${formatDurationHMS(projection.lowSec)}–${formatDurationHMS(projection.highSec)}). ambitious, but you can still save it.`;
}

export const ON_GOAL_TOLERANCE_SEC = 5;

export type GoalGapVerdict = 'behind' | 'ahead' | 'on';

/** The projection against the goal, in words: "8:29 behind", "2:10 ahead" or "on goal". */
export function goalGap(
    goalSec: number,
    predictedSec: number,
): { verdict: GoalGapVerdict; label: string } {
    const gapSec = Math.round(predictedSec) - goalSec;
    if (Math.abs(gapSec) <= ON_GOAL_TOLERANCE_SEC) {
        return { verdict: 'on', label: 'on goal' };
    }
    const verdict = gapSec > 0 ? 'behind' : 'ahead';

    return {
        verdict,
        label: `${formatDurationHMS(Math.abs(gapSec))} ${verdict}`,
    };
}

const STATE_LABEL: Record<Exclude<RaceAmbitionState, 'unknown'>, string> = {
    on_track: 'on track',
    ambitious: 'ambitious',
    unsupported: 'unsupported',
    low_evidence: 'low evidence',
};

/** The race ambition's band by name, or null while there is nothing to compare. */
export function ambitionBand(ambition: RaceAmbition): string | null {
    return ambition.state === 'unknown' ? null : STATE_LABEL[ambition.state];
}

/** What the band compares, in one plain sentence. */
export function ambitionNote(
    ambition: RaceAmbition,
    support: RaceSupport,
): string {
    if (ambition.state === 'unknown' || ambition.supported_time_sec === null) {
        return (
            support.limitation ?? 'not enough recent results to compare yet.'
        );
    }
    const gap = Math.abs(ambition.gap_pct ?? 0);

    switch (ambition.state) {
        case 'low_evidence':
            return 'your recent results cover less than half this distance.';
        case 'unsupported':
        case 'ambitious':
            return `your target is ${gap}% faster than your recent runs support.`;
        default:
            return 'your target is within 3% of what your recent runs support.';
    }
}

/** The duel's right-hand eyebrow: "on track for" only in the on-track band with the supported time not behind the target. */
export function supportedEyebrow(ambition: RaceAmbition): string {
    if (
        ambition.state === 'on_track' &&
        ambition.supported_time_sec !== null &&
        goalGap(ambition.target_time_sec, ambition.supported_time_sec)
            .verdict !== 'behind'
    ) {
        return 'on track for';
    }

    return 'supported';
}

const NAMED_DISTANCES: readonly (readonly [number, string])[] = [
    [5_000, '5K'],
    [10_000, '10K'],
    [15_000, '15K'],
    [21_097.5, 'half marathon'],
    [42_195, 'marathon'],
];

const NAMED_DISTANCE_TOLERANCE = 0.01;

/** "10K" or "half marathon" for a standard distance, "7.3 km" for anything else. */
export function raceDistanceLabel(meters: number): string {
    const named = NAMED_DISTANCES.find(
        ([standard]) =>
            Math.abs(meters - standard) / standard <= NAMED_DISTANCE_TOLERANCE,
    );

    return named?.[1] ?? `${(meters / 1000).toFixed(1)} km`;
}

/** "10 km" or "21.1 km": a race's distance as a length, where {@link raceDistanceLabel} gives its name. */
export function raceKmLabel(meters: number): string {
    return `${Number((meters / 1000).toFixed(1))} km`;
}

/** The line under the supported time naming the effort it rests on. */
export function supportedBasisLine(ambition: RaceAmbition): string | null {
    if (ambition.supported_time_sec === null || ambition.basis === null) {
        return null;
    }

    return `based on your ${raceDistanceLabel(ambition.basis.distance_m)} on ${formatNaiveMonthDayId(ambition.basis.performed_on)}`;
}

/** "thursday, mar 18 · 84 days": race day, and how far off it is. */
export function raceWhen(raceDate: string, days: number): string {
    if (days === 0) {
        return 'today';
    }
    const date = formatNaiveIdDate(raceDate);
    if (days < 0) {
        return date;
    }

    return `${date} · ${days === 1 ? 'tomorrow' : `${days} days`}`;
}

/** A result against its goal: "0:27 faster", "1:10 slower" or "on target". */
export function resultAgainstGoal(
    goalSec: number,
    finishSec: number,
): { met: boolean; label: string } {
    const diff = finishSec - goalSec;

    return {
        met: diff <= 0,
        label:
            diff === 0
                ? 'on target'
                : `${formatDurationHMS(Math.abs(diff))} ${diff < 0 ? 'faster' : 'slower'}`,
    };
}

/** What the demo-blocked modal says when a demo visitor tries to change a race. */
export const RACE_DEMO_BLOCKED = {
    title: 'race plans stay put in the demo',
    body: "this is the shared demo, so its race stays the same for everyone who drops by. connect your own Strava and set the race you're actually training for.",
} as const;

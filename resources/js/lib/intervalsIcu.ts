import type { IntervalsIcuSyncStatus } from '@/types/generated';

/** Where today's workout stands on intervals.icu, `broken` when the key stopped working. */
export type TodayIntervalsIcu = IntervalsIcuSyncStatus | 'broken';

const PROBLEM: Record<Exclude<TodayIntervalsIcu, 'sent'>, string> = {
    no_threshold_hr:
        'not sent to intervals.icu: set your threshold heart rate there first.',
    unreachable: "couldn't reach intervals.icu. trying again.",
    broken: 'intervals.icu stopped accepting your key. reconnect it in settings.',
};

/** Why today's workout did not reach intervals.icu; null once it has. */
export function intervalsIcuProblem(
    status: TodayIntervalsIcu | null,
): string | null {
    return status === null || status === 'sent' ? null : PROBLEM[status];
}

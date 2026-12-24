import type { SeasonSummaryWeek } from '@/lib/plan';

type PhaseWeek = Pick<SeasonSummaryWeek, 'phase' | 'zone'>;

/** The shared group key every week before the race block opens displays under, regardless of the self-scaled cycle's own build/deload phase. */
export const GENERAL_PHASE_KEY = 'general';

/**
 * The identity a week displays as: its own phase inside the race block, or
 * one shared "maintain" identity for every `zone: general` week — the
 * self-scaled cycle alternates Build/Deload before the block opens, and
 * naming that would read as noise rather than as the season's real arc. Used
 * everywhere a week's phase would otherwise be shown or grouped: the phase
 * ribbon and the timeline's phase runs.
 */
export function phaseGroupKey(week: PhaseWeek): string {
    return week.zone === 'general' ? GENERAL_PHASE_KEY : week.phase;
}

/** The season card's phase: like phaseGroupKey, but a deload inside the general zone still reads as one. */
export function seasonPhaseKey(week: PhaseWeek): string {
    return week.zone === 'general' && week.phase === 'deload'
        ? 'deload'
        : phaseGroupKey(week);
}

export const PHASE_LABEL: Record<string, string> = {
    base: 'base',
    build: 'build',
    peak: 'peak',
    taper: 'taper',
    deload: 'deload',
    [GENERAL_PHASE_KEY]: 'maintain',
};

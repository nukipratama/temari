import type { ReactNode } from 'react';

import { Link } from '@inertiajs/react';

import type { SeasonSummaryWeek } from '@/lib/plan';
import type { PlanRaceCard as PlanRaceCardPayload } from '@/types/inertia';

import AddRacePrompt from '@/components/plan/AddRacePrompt';
import PhaseRibbon from '@/components/plan/PhaseRibbon';
import { leadsWithRace } from '@/components/plan/PlanRaceCard';
import SeasonGoalsRow, {
    type SeasonGoal,
} from '@/components/plan/SeasonGoalsRow';
import { Card } from '@/components/ui/card';
import { formatNaiveMonthDayId, formatRaceTime } from '@/lib/pace';
import { nextPhaseOf, weeksLabel } from '@/lib/plan';
import { PHASE_LABEL, seasonPhaseKey } from '@/lib/planPhases';
import { raceDistanceLabel } from '@/lib/raceGoal';

function RaceSlot({
    raceCard,
}: Readonly<{ raceCard: PlanRaceCardPayload | null }>) {
    if (raceCard === null) {
        return <AddRacePrompt className="mt-2" />;
    }

    if (
        raceCard.state !== 'result_recorded' ||
        raceCard.finish_time_sec === null
    ) {
        return null;
    }

    return (
        <p className="type-label mt-1 text-text-2">
            {formatNaiveMonthDayId(raceCard.race_date)} ·{' '}
            {raceDistanceLabel(raceCard.distance_m)}{' '}
            {formatRaceTime(raceCard.finish_time_sec)}
            {raceCard.finish_time_sec <= raceCard.goal_time_sec && (
                <span className="text-horizon-ink"> ✓</span>
            )}
            {' · '}
            <Link
                href="/race"
                className="focus-ring hit-area font-semibold text-horizon-ink active:opacity-70"
            >
                next race ›
            </Link>
        </p>
    );
}

/**
 * The race and the season it closes, in one card: the race with its countdown
 * and goal, or the current phase when no race leads, over the phase ribbon,
 * then where the season stands and its goals.
 */
export default function SeasonHeaderCard({
    weekIndex,
    totalWeeks,
    adherencePct,
    weeks,
    raceCard,
    race,
    underReadyLine = null,
    goals,
}: Readonly<{
    weekIndex: number;
    totalWeeks: number;
    adherencePct: number | null;
    weeks: SeasonSummaryWeek[];
    /** No race, or a result recorded this past week, shows under the headline. */
    raceCard: PlanRaceCardPayload | null;
    /** The goal race still to run or to confirm, as the caller draws it. */
    race?: ReactNode;
    /** Served once, when the season opened with less than a full race block left. */
    underReadyLine?: string | null;
    goals: SeasonGoal[];
}>) {
    const currentWeek = weeks.find((w) => w.type === 'current');
    const phaseKey = currentWeek && seasonPhaseKey(currentWeek);
    const phase = phaseKey && (PHASE_LABEL[phaseKey] ?? phaseKey);
    const next = nextPhaseOf(weeks);
    const raceLeads = leadsWithRace(raceCard);
    const place = `week ${weekIndex} of ${totalWeeks}`;

    return (
        <Card render={<section aria-label="season" />}>
            {raceLeads
                ? race
                : phase && <h2 className="type-title">{phase} week</h2>}
            <RaceSlot raceCard={raceCard} />
            <PhaseRibbon weeks={weeks} />
            <p className="type-label mt-3 text-text-2">
                {[
                    raceLeads && phase ? `${phase}, ${place}` : place,
                    next &&
                        `${PHASE_LABEL[next.key] ?? next.key} in ${weeksLabel(next.inWeeks)}`,
                    adherencePct != null && `${adherencePct}% adherence`,
                ]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
            {underReadyLine && (
                <p className="type-label mt-2 text-text-2">{underReadyLine}</p>
            )}
            <SeasonGoalsRow goals={goals} />
        </Card>
    );
}

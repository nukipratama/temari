import type { PastRace, RaceOutcomeState } from '@/types/inertia';

import DemoBlockedModal from '@/components/DemoBlockedModal';
import FinishTimeForm from '@/components/race/FinishTimeForm';
import FoldCard from '@/components/ui/FoldCard';
import PillButton from '@/components/ui/PillButton';
import { useRaceOutcome } from '@/hooks/useRaceOutcome';
import { formatDurationHMS, formatKm, formatNaiveMonthDayId } from '@/lib/pace';
import {
    RACE_DEMO_BLOCKED,
    raceKmLabel,
    resultAgainstGoal,
} from '@/lib/raceGoal';

const STATE_COPY: Record<RaceOutcomeState, string> = {
    pending: 'waiting for you to say how it went',
    confirmed: 'result saved',
    did_not_run: 'marked as not run',
    cancelled: 'marked as called off',
};

function summaryOf(race: PastRace): { title: string; detail: string } {
    const name = race.name ?? raceKmLabel(race.distance_m);
    const date = formatNaiveMonthDayId(race.race_date);
    const { state, finish_time_sec: finishSec } = race.outcome;

    return state === 'confirmed' && finishSec !== null
        ? {
              title: `${name} ${formatDurationHMS(finishSec)}`,
              detail: `${date} · ${resultAgainstGoal(race.goal_time_sec, finishSec).label}`,
          }
        : { title: name, detail: `${date} · ${STATE_COPY[state]}` };
}

/**
 * A passed race and what became of it, open while it still waits for an answer.
 * Nothing is counted until the athlete confirms a run, enters a time, or says
 * they did not run; any answer can be changed later.
 */
export default function RaceOutcomeCard({
    race,
    correcting = false,
}: Readonly<{
    race: PastRace;
    /** The hero above already tells the result, so the row only offers to change it. */
    correcting?: boolean;
}>) {
    const outcome = useRaceOutcome(race.id);
    const { suggestion, state } = race.outcome;
    const { title, detail } = correcting
        ? {
              title: 'wrong result?',
              detail: "enter another time, or say you didn't run",
          }
        : summaryOf(race);

    return (
        <>
            <FoldCard
                key={outcome.saves}
                title={title}
                detail={detail}
                defaultOpen={state === 'pending'}
            >
                <div className="flex flex-col gap-3">
                    {suggestion && (
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="type-body">
                                {suggestion.name ?? 'run'}
                                {' · '}
                                {formatKm(suggestion.distance_m, 1)} km
                                {' · '}
                                {formatDurationHMS(suggestion.elapsed_time_sec)}
                            </span>
                            <PillButton
                                tone="horizon"
                                size="sm"
                                disabled={outcome.processing}
                                onClick={() =>
                                    outcome.confirmRun(suggestion.activity_id)
                                }
                            >
                                confirm this run
                            </PillButton>
                        </div>
                    )}
                    <FinishTimeForm
                        processing={outcome.processing}
                        onSave={outcome.saveTime}
                    />
                    <PillButton
                        tone="ghost"
                        size="sm"
                        className="self-start"
                        disabled={outcome.processing}
                        onClick={outcome.didNotRun}
                    >
                        i did not run it
                    </PillButton>
                </div>
            </FoldCard>
            <DemoBlockedModal
                open={outcome.demoBlocked}
                onClose={outcome.closeDemoBlocked}
                {...RACE_DEMO_BLOCKED}
            />
        </>
    );
}

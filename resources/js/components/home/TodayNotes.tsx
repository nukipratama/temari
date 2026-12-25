import type { ReactNode } from 'react';

import { CloudRain, Thermometer } from 'lucide-react';

import type { WeatherLine, WeekPlanDay } from '@/types/inertia';

import { ChangeRow } from '@/components/plan/DeltaPair';
import { Card } from '@/components/ui/card';
import DownloadNotice from '@/components/ui/DownloadNotice';
import { Icon } from '@/components/ui/Icon';
import {
    type TodayIntervalsIcu,
    intervalsIcuProblem,
} from '@/lib/intervalsIcu';
import { lazyIsland } from '@/lib/lazyIsland';
import { easedFromDelta, paceEaseDelta, type PaceEaseDelta } from '@/lib/plan';

const QualityOverrideAction = lazyIsland(
    () => import('@/components/plan/QualityOverrideAction'),
);

function Note({ children }: Readonly<{ children: ReactNode }>) {
    return <p className="type-body text-pretty">{children}</p>;
}

/** Null once nothing is left to show: a credited day drops the reason, and an ease may move neither type nor distance. */
function sessionEaseOf(day: WeekPlanDay) {
    if (day.eased_from === null) {
        return null;
    }
    const delta = easedFromDelta(day.eased_from, day);
    const { voice } = day.eased_from;

    return delta.typeFrom === null && delta.distanceFrom === null && !voice
        ? null
        : { delta, voice };
}

function EasedSession({
    delta,
    voice,
}: Readonly<NonNullable<ReturnType<typeof sessionEaseOf>>>) {
    return (
        <div className="flex flex-col gap-1.5">
            {delta.typeFrom !== null && (
                <ChangeRow
                    label="type"
                    from={delta.typeFrom}
                    to={delta.typeTo}
                    direction="neutral"
                    tag="eased"
                />
            )}
            {delta.distanceFrom !== null && (
                <ChangeRow
                    label="km"
                    from={delta.distanceFrom}
                    to={delta.distanceTo}
                    direction={delta.direction}
                    tag="eased"
                />
            )}
            {voice && <Note>{voice}</Note>}
        </div>
    );
}

function EasedPace({
    delta,
    voice,
}: Readonly<{ delta: PaceEaseDelta; voice: string | null }>) {
    return (
        <div className="flex flex-col gap-1.5">
            <ChangeRow
                label="pace"
                from={delta.from}
                to={delta.to}
                direction="neutral"
                tag="eased"
            />
            {voice && <Note>{voice}</Note>}
        </div>
    );
}

/**
 * What changes how today should be run, in the open under the hero: rain or
 * heat, what the plan eased and why, safety advice, the week's hard minutes
 * running low, and a workout that did not reach the watch. Nothing to say
 * draws nothing.
 */
export default function TodayNotes({
    day,
    weatherLine,
    budgetNote,
    intervalsIcu,
}: Readonly<{
    day: WeekPlanDay;
    /** Today's rain or heat, only when it should change the run. */
    weatherLine: WeatherLine | null;
    /** From {@link hardBudgetNote}: the week's hard minutes are nearly gone. */
    budgetNote: string | null;
    intervalsIcu: TodayIntervalsIcu | null;
}>) {
    const syncProblem =
        day.session_type === 'rest' ? null : intervalsIcuProblem(intervalsIcu);
    const notes = [
        day.result_note,
        day.advice_note,
        budgetNote,
        syncProblem,
    ].filter((note): note is string => Boolean(note));
    const sessionEase = sessionEaseOf(day);
    const paceEase =
        day.pace_eased_from && paceEaseDelta(day.pace_eased_from, day);
    const override =
        day.override?.kind === 'readiness_ease' ? day.override : null;

    if (
        weatherLine === null &&
        notes.length === 0 &&
        sessionEase === null &&
        paceEase === null &&
        override === null
    ) {
        return null;
    }

    return (
        <Card padding="card" className="flex flex-col gap-3">
            {weatherLine !== null && (
                <p className="type-body flex items-start gap-2 text-pretty">
                    <Icon
                        icon={
                            weatherLine.kind === 'rain'
                                ? CloudRain
                                : Thermometer
                        }
                        width={18}
                        height={18}
                        aria-hidden="true"
                        className="mt-0.5 shrink-0 text-icon-accent"
                    />
                    {weatherLine.line}
                </p>
            )}
            {sessionEase !== null && <EasedSession {...sessionEase} />}
            {paceEase !== null && (
                <EasedPace
                    delta={paceEase}
                    voice={day.pace_eased_from?.voice ?? null}
                />
            )}
            {notes.map((note) => (
                <Note key={note}>{note}</Note>
            ))}
            {override !== null && (
                <QualityOverrideAction
                    missing={(state) => (
                        <DownloadNotice
                            what="your options for today"
                            {...state}
                            inline
                        />
                    )}
                    sessionId={day.id}
                    override={override}
                />
            )}
        </Card>
    );
}

import {
    DEMO_RECORDS,
    DEMO_TODAY,
    DEMO_TREND,
    DEMO_WEEK,
    EASY_HARD_MINUTES,
    EASY_SPLITS,
} from '@/components/landing/demoRuns';
import { DayCellBody, weekBarScaleKm } from '@/components/plan/DayCell';
import SplitsChart from '@/components/run/SplitsChart';
import { Card } from '@/components/ui/card';
import StatTile from '@/components/ui/StatTile';
import { cn } from '@/lib/cn';
import { verdictHeadline, verdictScore } from '@/lib/verdict';

const sumKm = (kms: ReadonlyArray<number | null>): string =>
    kms.reduce<number>((sum, km) => sum + (km ?? 0), 0).toFixed(1);

const RAN_KM = sumKm(DEMO_WEEK.map((day) => day.actual_km));
const PLANNED_KM = sumKm(DEMO_WEEK.map((day) => day.distance_km));
const SCALE_KM = weekBarScaleKm(DEMO_WEEK);

const NOTE_CLASS = 'type-label mt-3 text-text-2';

/** What a connected runner opens: the app's own parts, drawn from demo numbers. */
export default function AppCards() {
    return (
        <section>
            <h2 className="type-title">then the rest of your running</h2>
            <p className="type-body mt-1 text-text-2">
                parts of the app, filled with demo numbers.
            </p>
            <div className="mt-4 grid gap-4 min-[900px]:grid-cols-2">
                <Card>
                    <SplitsChart
                        rows={EASY_SPLITS}
                        hardMinutes={EASY_HARD_MINUTES}
                    />
                    <p className={NOTE_CLASS}>
                        every run gets a note on what happened, and you can ask
                        it questions.
                    </p>
                </Card>
                <Card>
                    <div className="flex items-baseline justify-between gap-3">
                        <h3 className="type-title">{RAN_KM} km this week</h3>
                        <p className="type-label text-text-2">
                            of {PLANNED_KM}
                        </p>
                    </div>
                    <ul className="mt-3 grid grid-cols-7 gap-1">
                        {DEMO_WEEK.map((day) => (
                            <li
                                key={day.date}
                                className={cn(
                                    'flex min-w-0 flex-col items-center gap-1 rounded-sm px-0.5 pt-1.5 pb-2',
                                    day.date === DEMO_TODAY &&
                                        'ring-[1.5px] ring-icon-accent ring-inset',
                                )}
                            >
                                <DayCellBody
                                    day={day}
                                    today={DEMO_TODAY}
                                    scaleKm={SCALE_KM}
                                />
                            </li>
                        ))}
                    </ul>
                    <p className={NOTE_CLASS}>
                        a plan sized from what you actually run. miss a day and
                        we write it off, we don&apos;t cram it in.
                    </p>
                </Card>
                <Card>
                    <h3 className="type-title">records</h3>
                    <ul className="mt-3 grid grid-cols-2 gap-2">
                        {DEMO_RECORDS.map((record) => (
                            <StatTile
                                key={record.label}
                                as="li"
                                label={record.label}
                                value={record.value}
                                sub={record.set}
                            />
                        ))}
                    </ul>
                </Card>
                <Card>
                    <h3 className="type-title">{verdictScore(DEMO_TREND)}</h3>
                    <p className="type-label mt-0.5 text-text-2">
                        against the same runs from before, last{' '}
                        {DEMO_TREND.window_days} days
                    </p>
                    <p className="type-voice mt-4 text-pretty">
                        {verdictHeadline(DEMO_TREND)}
                    </p>
                    <p className={NOTE_CLASS}>
                        with fewer than three matches, we say it&apos;s too
                        early. nobody else&apos;s runs come into it.
                    </p>
                </Card>
            </div>
        </section>
    );
}

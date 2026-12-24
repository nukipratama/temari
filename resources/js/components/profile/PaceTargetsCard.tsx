import { Card } from '@/components/ui/card';
import Chip from '@/components/ui/Chip';
import { formatNaiveMonthDayId, formatPace } from '@/lib/pace';
import { PR_CATEGORY_LABELS } from '@/lib/pr';
import { raceDistanceLabel } from '@/lib/raceGoal';

export interface TrainingPaces {
    easy: number;
    marathon: number;
    threshold: number;
    interval: number;
}

/** Which PR these targets were computed from, and when it was set. */
export interface VdotSource {
    category: string;
    /** `Y-m-d`. */
    set_at: string;
    /** The evidence is older than the estimator's recency window. */
    stale: boolean;
    confidence: string;
    evidence_id: number | null;
    evidence_kind: string | null;
    distance_m: number | null;
    corroborating_quality_count: number;
    quality_category: string | null;
    quality_set_at: string | null;
    quality_evidence_kind: string | null;
    quality_distance_m: number | null;
}

/** One training day of the current week — `WeekSessionTypesBuilder`. */
export interface WeekSession {
    /** Lowercase short weekday, `mon` … `sun`. */
    weekday: string;
    session_type: string;
    distance_km: number;
    /** Set on the entry for the server's own today, so the accent never follows a viewer clock. */
    is_today: boolean;
}

type PaceKey = keyof TrainingPaces;

const RUNGS: {
    key: PaceKey;
    label: string;
    sessionType: string;
    fallback: string;
}[] = [
    {
        key: 'easy',
        label: 'easy',
        sessionType: 'easy',
        fallback: 'most of your runs',
    },
    {
        key: 'marathon',
        label: 'long run',
        sessionType: 'long',
        fallback: 'long steady efforts',
    },
    {
        key: 'threshold',
        label: 'tempo',
        sessionType: 'tempo',
        fallback: 'comfortably hard, 20–40 min',
    },
    {
        key: 'interval',
        label: 'interval',
        sessionType: 'interval',
        fallback: 'short hard reps',
    },
];

function prLabel(category: string): string {
    return (PR_CATEGORY_LABELS[category] ?? category).toLowerCase();
}

function distanceLabel(km: number): string {
    return km >= 1 ? ` · ${Math.round(km)}k` : '';
}

function hintFor(rung: (typeof RUNGS)[number], week: WeekSession[]): string {
    if (week.length === 0) {
        return rung.fallback;
    }

    const days = week.filter(
        (session) => session.session_type === rung.sessionType,
    );
    if (days.length === 0) {
        return 'none this week';
    }
    const [only] = days;
    if (only !== undefined && days.length === 1) {
        return `${only.weekday}${distanceLabel(only.distance_km)}`;
    }

    return days.map((session) => session.weekday).join(', ');
}

/** The pace today's session is run at, and null on a rest day or a day off-plan. */
function todaysPaceKey(week: WeekSession[]): PaceKey | null {
    const today = week.find((session) => session.is_today);
    if (today === undefined) {
        return null;
    }

    return (
        RUNGS.find((rung) => rung.sessionType === today.session_type)?.key ??
        null
    );
}

function evidenceLabel(category: string, distanceM: number | null): string {
    if (PR_CATEGORY_LABELS[category] === undefined && distanceM !== null) {
        return raceDistanceLabel(distanceM);
    }

    return `${prLabel(category)} record`;
}

function sourceLine(source: VdotSource | null): string {
    if (source === null) {
        return 'per km';
    }

    return `per km, from your ${evidenceLabel(source.category, source.distance_m)} on ${formatNaiveMonthDayId(source.set_at)}`;
}

/** The four training paces, slowest first, each with what this week asks of it. */
export default function PaceTargetsCard({
    paces,
    source = null,
    weekSessions = [],
}: Readonly<{
    paces: TrainingPaces;
    source?: VdotSource | null;
    weekSessions?: WeekSession[];
}>) {
    const todayKey = todaysPaceKey(weekSessions);

    return (
        <Card>
            <div className="flex items-center justify-between gap-3">
                <h2 className="type-title">your paces</h2>
                {source?.stale && <Chip tone="horizon">old result</Chip>}
            </div>
            <p className="type-label text-text-2">{sourceLine(source)}</p>
            {source?.quality_category && source.quality_set_at && (
                <p className="type-label text-text-2">
                    {`tempo and interval from your ${evidenceLabel(source.quality_category, source.quality_distance_m)} on ${formatNaiveMonthDayId(source.quality_set_at)}`}
                </p>
            )}
            <ul className="mt-2 -mb-2">
                {RUNGS.map((rung) => (
                    <li
                        key={rung.key}
                        className="flex items-center justify-between gap-3 py-2"
                    >
                        <span className="min-w-0">
                            <span className="type-body flex items-center gap-2 font-bold">
                                {rung.label}
                                {rung.key === todayKey && (
                                    <Chip tone="horizon">today</Chip>
                                )}
                            </span>{' '}
                            <span className="type-label block text-text-2">
                                {hintFor(rung, weekSessions)}
                            </span>
                        </span>
                        <b className="type-title tabular-nums">
                            {formatPace(paces[rung.key])}
                        </b>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

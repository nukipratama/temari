import { Link } from '@inertiajs/react';

import { formatPace } from '@/lib/pace';
import { activityUrl } from '@/lib/routes';

interface RouteRun {
    activity_id: number;
    pace_sec_per_km: number;
}

export interface SameRoute {
    /** Which visit to the route this is, counting every run on it. */
    visit: number;
    /** Of the similar earlier runs only; null when that is the latest one. */
    fastest: RouteRun | null;
    latest: RouteRun;
}

function ordinal(n: number): string {
    const teen = n % 100 >= 11 && n % 100 <= 13;
    const suffix = teen ? 'th' : (['th', 'st', 'nd', 'rd'][n % 10] ?? 'th');

    return `${n}${suffix}`;
}

/** The run against the runner's own earlier ones on this route, as facts with no verdict. */
export default function SameRouteLine({
    route,
}: Readonly<{ route: SameRoute }>) {
    const { visit, fastest, latest } = route;

    return (
        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-border-strong px-4 py-3 font-sans text-xs text-text-2">
            <p className="font-bold text-foreground">
                <span className="font-mono tabular-nums">{ordinal(visit)}</span>{' '}
                time on this route
            </p>
            {fastest === null ? (
                <p>
                    <PaceLink label="last similar run" run={latest} />
                </p>
            ) : (
                <p>
                    similar runs: <PaceLink label="fastest" run={fastest} /> ·{' '}
                    <PaceLink label="last" run={latest} />
                </p>
            )}
        </div>
    );
}

function PaceLink({ label, run }: Readonly<{ label: string; run: RouteRun }>) {
    return (
        <Link
            href={activityUrl({ activity_id: run.activity_id })}
            className="pressable focus-ring hit-area rounded-xs whitespace-nowrap"
        >
            {label}{' '}
            <b className="font-mono tabular-nums text-foreground">
                {formatPace(run.pace_sec_per_km)}/km
            </b>
        </Link>
    );
}

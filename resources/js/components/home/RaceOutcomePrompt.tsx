import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';

import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import { formatNaiveIdDate } from '@/lib/pace';

export interface PendingRaceOutcome {
    id: number;
    name: string | null;
    race_date: string;
}

/**
 * A passed race nobody has confirmed yet: nothing is graded or counted as a
 * miss until the athlete says how it went, so Home asks once, plainly.
 */
export default function RaceOutcomePrompt({
    race,
}: Readonly<{ race: PendingRaceOutcome }>) {
    return (
        <Card render={<section />}>
            <p className="type-title text-balance">
                how did {race.name ?? 'your race'} go?
            </p>
            <p className="type-body mt-1.5 mb-3 text-text-2">
                {formatNaiveIdDate(race.race_date)} has passed. confirm the run
                or enter your time, so recovery follows the race you ran. until
                then nothing counts as a miss.
            </p>
            <Link
                href="/race"
                className="focus-ring pressable inline-flex items-center gap-1 type-label rounded-xs text-icon-accent"
            >
                tell temari
                <Icon icon={ArrowRight} width={14} height={14} aria-hidden />
            </Link>
        </Card>
    );
}

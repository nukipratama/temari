import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import type { ActiveRace } from '@/types/inertia';

import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import { RACE_PATH } from '@/lib/navRoutes';
import { daysUntilId, useTodayIso } from '@/lib/pace';

function raceLine(race: ActiveRace, today: string): string {
    const name = race.name ?? 'your race';
    const days = daysUntilId(race.race_date, today);

    if (days < 0) {
        return `${name} is over`;
    }
    if (days === 0) {
        return `${name} is today`;
    }

    return days === 1 ? `${name} is tomorrow` : `${name} in ${days} days`;
}

/** The race in one line; its target, support and pacing live on /race. */
export default function RaceLine({
    race,
}: Readonly<{ race: ActiveRace | null }>) {
    const today = useTodayIso();

    return (
        <Card padding="none">
            <Link
                href={RACE_PATH}
                className="pad-card pressable focus-ring type-title flex items-center justify-between gap-3 rounded-panel transition-colors hover:bg-muted"
            >
                <span className="min-w-0 break-words">
                    {race === null ? 'set a race' : raceLine(race, today)}
                </span>
                <Icon
                    icon={ChevronRight}
                    width={20}
                    height={20}
                    aria-hidden
                    className="flex-none"
                />
            </Link>
        </Card>
    );
}

import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import { formatNaiveMonthDayId } from '@/lib/pace';
import {
    formatRecord,
    RECORD_CATEGORIES,
    type RaceDistanceRecord,
} from '@/lib/records';

/** The way to every record, naming the newest race-distance one. */
export default function RecordsRow({
    records,
}: Readonly<{ records: ReadonlyArray<RaceDistanceRecord> }>) {
    const newest = records
        .filter((record) => record.set_at !== null)
        .toSorted((a, b) => b.set_at!.localeCompare(a.set_at!))[0];

    if (newest === undefined || newest.value_sec === null) {
        return null;
    }

    const { label, kind } = RECORD_CATEGORIES[newest.category];

    return (
        <Card padding="none">
            <Link
                href="/records"
                className="pad-card pressable focus-ring flex items-center gap-3 rounded-panel transition-colors hover:bg-muted"
            >
                <span className="min-w-0 flex-1">
                    <span className="type-title block">records</span>{' '}
                    <span className="type-label mt-0.5 block text-text-2">
                        {`latest: ${label} in ${formatRecord(newest.value_sec, kind)} on ${formatNaiveMonthDayId(newest.set_at)}`}
                    </span>
                </span>
                <Icon
                    icon={ChevronRight}
                    className="size-5 flex-none"
                    aria-hidden
                />
            </Link>
        </Card>
    );
}

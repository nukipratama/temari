import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import { formatShortDateId } from '@/lib/pace';
import {
    formatRecord,
    RECORD_CATEGORIES,
    type RecordCategoryKey,
} from '@/lib/records';

const TILE_CLASS = 'block h-full rounded-sm bg-secondary pad-card';
const RECORD_COUNT = Object.keys(RECORD_CATEGORIES).length;

export interface RaceDistanceRecord {
    category: RecordCategoryKey;
    value_sec: number | null;
    set_at: string | null;
}

/** The four race-distance records, each opening its own page, and the way to the rest. */
export default function RecordTiles({
    records,
}: Readonly<{ records: ReadonlyArray<RaceDistanceRecord> }>) {
    return (
        <Card>
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="type-title">records</h2>
                <Link
                    href="/records"
                    aria-label={`all ${RECORD_COUNT} records`}
                    className="type-label pressable focus-ring hit-area inline-flex items-center gap-1 rounded-xs text-text-2"
                >
                    all {RECORD_COUNT}
                    <Icon icon={ChevronRight} className="size-4" aria-hidden />
                </Link>
            </div>
            <ul className="mt-3 grid grid-cols-2 gap-2">
                {records.map((record) => (
                    <li key={record.category}>
                        <RecordTile record={record} />
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function RecordTile({ record }: Readonly<{ record: RaceDistanceRecord }>) {
    const meta = RECORD_CATEGORIES[record.category];
    const label = (
        <span className="type-label block text-text-2">{meta.label}</span>
    );

    if (record.value_sec === null) {
        return (
            <div className={TILE_CLASS}>
                {label}
                <span className="type-title mt-1 block text-text-3">
                    not yet
                </span>
                <span className="type-label mt-1 block text-text-3">
                    {meta.sets}
                </span>
            </div>
        );
    }

    return (
        <Link
            href={`/records/${record.category}`}
            className={`${TILE_CLASS} pressable focus-ring`}
        >
            {label}
            <span className="type-title mt-1 block whitespace-nowrap">
                {formatRecord(record.value_sec, meta.kind)}
            </span>
            <span className="type-label mt-1 block text-text-3">
                {formatShortDateId(record.set_at)}
            </span>
        </Link>
    );
}

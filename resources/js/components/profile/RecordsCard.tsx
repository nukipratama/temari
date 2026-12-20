import { Link } from '@inertiajs/react';

import Eyebrow from '@/components/ui/Eyebrow';
import { formatShortDateId } from '@/lib/pace';
import {
    formatRecord,
    RECORD_CATEGORIES,
    type RecordCategoryKey,
} from '@/lib/records';

export interface ProfileRecord {
    category: RecordCategoryKey;
    value_sec: number | null;
    set_at: string | null;
}

/** The four race-distance bests, each opening its record, with the way to all of them. */
export default function RecordsCard({
    records,
}: Readonly<{ records: ReadonlyArray<ProfileRecord> }>) {
    return (
        <section>
            <div className="flex items-baseline justify-between gap-3">
                <Eyebrow as="h2" token="small" tone="ink-2">
                    Records
                </Eyebrow>
                <Link
                    href="/records"
                    className="pressable text-sm text-text-2 underline-offset-4 hover:underline"
                >
                    see all
                </Link>
            </div>
            <ul className="mt-3 grid grid-cols-2 gap-2">
                {records.map((record) => {
                    const meta = RECORD_CATEGORIES[record.category];
                    return (
                        <li key={record.category}>
                            <Link
                                href={`/records/${record.category}`}
                                className="pressable block rounded-sm bg-secondary pad-card"
                            >
                                <span className="text-label-micro text-text-3">
                                    {meta.label}
                                </span>
                                {record.value_sec === null ? (
                                    <span className="mt-1 block font-mono text-stat-tile-fit text-text-3 md:text-stat-tile">
                                        not yet
                                    </span>
                                ) : (
                                    <span className="mt-1 block font-mono text-stat-tile-fit font-bold whitespace-nowrap tabular-nums text-foreground md:text-stat-tile">
                                        {formatRecord(
                                            record.value_sec,
                                            meta.kind,
                                        )}
                                    </span>
                                )}
                                <span className="mt-1 block text-xs text-text-3">
                                    {record.set_at === null
                                        ? meta.sets
                                        : formatShortDateId(record.set_at)}
                                </span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

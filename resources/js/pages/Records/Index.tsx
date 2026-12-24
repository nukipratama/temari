import { Head, Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import PageHero from '@/components/ui/PageHero';
import { appLayout } from '@/layouts/appLayout';
import { cn } from '@/lib/cn';
import { formatShortDateId } from '@/lib/pace';
import {
    formatRecord,
    RECORD_CATEGORIES,
    RECORD_ROW_CLASS,
    type RecordCategoryKey,
} from '@/lib/records';

export interface RecordRow {
    category: RecordCategoryKey;
    value_sec: number | null;
    set_at: string | null;
    activity_id: number | null;
}

interface RecordGroup {
    key: 'distances' | 'pace';
    records: RecordRow[];
}

export default function RecordsIndex({
    groups,
}: Readonly<{ groups: RecordGroup[] }>) {
    return (
        <>
            <Head title="Records" />
            <PageContainer className="flex flex-col gap-4">
                <PageHero size="quote-lg" italic>
                    every best, and how it came down.
                </PageHero>

                {groups.map((group) => (
                    <Card key={group.key}>
                        <h2 className="type-title">
                            {group.key === 'distances'
                                ? 'distances'
                                : 'best pace held'}
                        </h2>
                        <ul className="mt-2">
                            {group.records.map((row) => (
                                <li key={row.category}>
                                    <RecordListRow row={row} />
                                </li>
                            ))}
                        </ul>
                    </Card>
                ))}
            </PageContainer>
        </>
    );
}

function RecordListRow({ row }: Readonly<{ row: RecordRow }>) {
    const meta = RECORD_CATEGORIES[row.category];

    if (row.value_sec === null) {
        return (
            <div className={cn(RECORD_ROW_CLASS, 'text-text-3')}>
                <span className="type-body flex-1 font-bold">{meta.label}</span>
                <span className="type-label">{meta.sets}</span>
                <span className="type-body">not yet</span>
            </div>
        );
    }

    return (
        <Link
            href={`/records/${row.category}`}
            className={cn(RECORD_ROW_CLASS, 'pressable focus-ring rounded-xs')}
        >
            <span className="type-body flex-1 font-bold">{meta.label}</span>
            <span className="type-label text-text-3">
                {formatShortDateId(row.set_at)}
            </span>
            <span className="type-body min-w-18 text-right font-extrabold whitespace-nowrap">
                {formatRecord(row.value_sec, meta.kind)}
                {meta.kind === 'pace' && (
                    <span className="type-label ml-0.5 text-text-3">/km</span>
                )}
            </span>
            <Icon
                icon={ChevronRight}
                className="size-4 flex-none text-text-3"
                aria-hidden
            />
        </Link>
    );
}

RecordsIndex.layout = appLayout;

import { Head, Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import Eyebrow from '@/components/ui/Eyebrow';
import { Icon } from '@/components/ui/Icon';
import LaneStack from '@/components/ui/LaneStack';
import PageContainer from '@/components/ui/PageContainer';
import PageHero from '@/components/ui/PageHero';
import { appLayout } from '@/layouts/appLayout';
import { formatShortDateId } from '@/lib/pace';
import {
    formatRecord,
    RECORD_CATEGORIES,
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
            <PageContainer>
                <header className="mb-8">
                    <PageHero eyebrow="Records" size="quote-lg" italic>
                        every best, <br />
                        <em className="italic text-horizon-ink">
                            and how it came down.
                        </em>
                    </PageHero>
                </header>

                <LaneStack>
                    {groups.map((group) => (
                        <section key={group.key}>
                            <Eyebrow as="h2" token="small" tone="ink-2">
                                {group.key === 'distances'
                                    ? 'Distances'
                                    : 'Best pace held'}
                            </Eyebrow>
                            <ul className="mt-3 divide-y divide-dashed divide-border">
                                {group.records.map((row) => (
                                    <li key={row.category}>
                                        <RecordListRow row={row} />
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ))}
                </LaneStack>
            </PageContainer>
        </>
    );
}

function RecordListRow({ row }: Readonly<{ row: RecordRow }>) {
    const meta = RECORD_CATEGORIES[row.category];

    if (row.value_sec === null) {
        return (
            <div className="flex items-baseline justify-between gap-3 py-3 text-text-3">
                <span className="text-sm">{meta.label}</span>
                <span className="text-right">
                    <span className="block font-mono text-sm">not yet</span>
                    <span className="block text-xs">{meta.sets}</span>
                </span>
            </div>
        );
    }

    return (
        <Link
            href={`/records/${row.category}`}
            className="pressable focus-ring flex items-center justify-between gap-3 py-3"
        >
            <span className="text-sm text-foreground">{meta.label}</span>
            <span className="flex items-center gap-1">
                <span className="text-right">
                    <span className="block font-mono text-base font-bold whitespace-nowrap tabular-nums text-foreground">
                        {formatRecord(row.value_sec, meta.kind)}
                        {meta.kind === 'pace' && (
                            <span className="ml-0.5 text-xs font-normal text-text-3">
                                /km
                            </span>
                        )}
                    </span>
                    <span className="block text-xs text-text-3">
                        {formatShortDateId(row.set_at)}
                    </span>
                </span>
                <Icon
                    icon={ChevronRight}
                    className="size-4 text-text-3"
                    aria-hidden
                />
            </span>
        </Link>
    );
}

RecordsIndex.layout = appLayout;

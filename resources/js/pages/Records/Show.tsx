import { Deferred, Head, Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import RecordStaircase, {
    type FormWeek,
    type RecordStep,
} from '@/components/records/RecordStaircase';
import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import PageTitle from '@/components/ui/PageTitle';
import { SkeletonChart } from '@/components/ui/Skeleton';
import { appLayout } from '@/layouts/appLayout';
import { cn } from '@/lib/cn';
import { formatShortDateId, useTodayIso } from '@/lib/pace';
import {
    formatRecord,
    RECORD_CATEGORIES,
    RECORD_ROW_CLASS,
    type RecordCategoryKey,
    type RecordKind,
} from '@/lib/records';

interface RecordsShowProps {
    category: RecordCategoryKey;
    steps: RecordStep[];
    goal_sec: number | null;
    form?: FormWeek[];
}

export default function RecordsShow({
    category,
    steps,
    goal_sec: goalSec,
    form,
}: Readonly<RecordsShowProps>) {
    const meta = RECORD_CATEGORIES[category];
    const today = useTodayIso();
    const current = steps.at(-1);
    const title =
        meta.kind === 'pace'
            ? `best pace, ${meta.label}`
            : `${meta.label} record`;

    return (
        <>
            <Head title={title} />
            <PageContainer className="flex flex-col gap-4">
                <header>
                    <PageTitle>{title}</PageTitle>
                    {current === undefined ? (
                        <>
                            <p className="type-figure mt-4 text-text-3">
                                not yet
                            </p>
                            <p className="type-body mt-3 text-text-2">
                                {meta.sets} to set it.
                            </p>
                        </>
                    ) : (
                        <>
                            <p className="type-hero mt-4 whitespace-nowrap">
                                {formatRecord(current.value_sec, meta.kind)}
                                {meta.kind === 'pace' && (
                                    <span className="type-title ml-1">
                                        {' '}
                                        /km
                                    </span>
                                )}
                            </p>
                            <p className="type-body mt-3 text-text-2">
                                set {formatShortDateId(current.set_at)}
                                {current.gain_sec !== null &&
                                    ` · ${formatRecord(current.gain_sec, 'pace')}${meta.kind === 'pace' ? '/km' : ''} faster than the one before`}
                            </p>
                        </>
                    )}
                </header>

                {current !== undefined && (
                    <>
                        <Card>
                            <h2 className="type-title">how it came down</h2>
                            <div className="mt-4">
                                <Deferred
                                    data="form"
                                    fallback={<SkeletonChart />}
                                >
                                    {() => (
                                        <RecordStaircase
                                            steps={steps}
                                            form={form ?? []}
                                            goalSec={goalSec}
                                            kind={meta.kind}
                                            today={today}
                                        />
                                    )}
                                </Deferred>
                            </div>
                        </Card>

                        <Card>
                            <h2 className="type-title">every record run</h2>
                            <ul className="mt-2">
                                {[...steps].reverse().map((step) => (
                                    <li key={step.set_at + step.value_sec}>
                                        <StepRow step={step} kind={meta.kind} />
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    </>
                )}
            </PageContainer>
        </>
    );
}

function gainLabel(gainSec: number, kind: RecordKind): string {
    return `−${formatRecord(gainSec, 'pace')}${kind === 'pace' ? '/km' : ''}`;
}

function StepRow({
    step,
    kind,
}: Readonly<{ step: RecordStep; kind: RecordKind }>) {
    const body = (
        <>
            <span className="type-body flex-1 font-bold">
                {formatShortDateId(step.set_at)}
            </span>
            <span className="type-label text-text-3">
                {step.gain_sec === null
                    ? 'first'
                    : gainLabel(step.gain_sec, kind)}
            </span>
            <span className="type-body min-w-18 text-right font-extrabold whitespace-nowrap">
                {formatRecord(step.value_sec, kind)}
            </span>
            {step.activity_id !== null && (
                <Icon
                    icon={ChevronRight}
                    className="size-4 flex-none text-text-3"
                    aria-hidden
                />
            )}
        </>
    );

    return step.activity_id === null ? (
        <div className={RECORD_ROW_CLASS}>{body}</div>
    ) : (
        <Link
            href={`/activities/${step.activity_id}`}
            className={cn(RECORD_ROW_CLASS, 'pressable focus-ring rounded-xs')}
        >
            {body}
        </Link>
    );
}

RecordsShow.layout = appLayout;

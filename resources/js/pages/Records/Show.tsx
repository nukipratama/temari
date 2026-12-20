import { Deferred, Head, Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import RecordStaircase, {
    type FormWeek,
    type RecordStep,
} from '@/components/records/RecordStaircase';
import Eyebrow from '@/components/ui/Eyebrow';
import { Icon } from '@/components/ui/Icon';
import LaneStack from '@/components/ui/LaneStack';
import PageContainer from '@/components/ui/PageContainer';
import { SkeletonChart } from '@/components/ui/Skeleton';
import { appLayout } from '@/layouts/appLayout';
import { formatShortDateId, useTodayIso } from '@/lib/pace';
import {
    formatRecord,
    RECORD_CATEGORIES,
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
            <PageContainer>
                <Eyebrow token="hero" tone="ink-2">
                    {title}
                </Eyebrow>

                {current === undefined ? (
                    <header className="mt-2">
                        <p className="font-mono text-display-lg text-text-3">
                            not yet
                        </p>
                        <p className="mt-2 text-sm text-text-2">
                            {meta.sets} to set it.
                        </p>
                    </header>
                ) : (
                    <>
                        <header className="mt-2">
                            <p className="font-mono text-display-lg font-bold whitespace-nowrap tabular-nums text-foreground">
                                {formatRecord(current.value_sec, meta.kind)}
                                {meta.kind === 'pace' && (
                                    <span className="ml-1 text-sm font-normal text-text-3">
                                        /km
                                    </span>
                                )}
                            </p>
                            <p className="mt-2 text-sm text-text-2">
                                set {formatShortDateId(current.set_at)}
                                {current.gain_sec !== null && (
                                    <>
                                        {' · '}
                                        <span className="font-mono tabular-nums">
                                            {formatRecord(
                                                current.gain_sec,
                                                'pace',
                                            )}
                                            {meta.kind === 'pace' && '/km'}
                                        </span>{' '}
                                        faster than the one before
                                    </>
                                )}
                            </p>
                        </header>

                        <LaneStack className="mt-8">
                            <section>
                                <Eyebrow as="h2" token="small" tone="ink-2">
                                    How it came down
                                </Eyebrow>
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
                            </section>

                            <section>
                                <Eyebrow as="h2" token="small" tone="ink-2">
                                    Every record run
                                </Eyebrow>
                                <ul className="mt-3 divide-y divide-dashed divide-border">
                                    {[...steps].reverse().map((step) => (
                                        <li key={step.set_at + step.value_sec}>
                                            <StepRow
                                                step={step}
                                                kind={meta.kind}
                                            />
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        </LaneStack>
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
            <span className="text-sm text-foreground">
                {formatShortDateId(step.set_at)}
            </span>
            <span className="flex items-center gap-3">
                <span className="font-mono text-xs tabular-nums text-text-3">
                    {step.gain_sec === null
                        ? 'first'
                        : gainLabel(step.gain_sec, kind)}
                </span>
                <span className="font-mono text-base font-bold whitespace-nowrap tabular-nums text-foreground">
                    {formatRecord(step.value_sec, kind)}
                </span>
                {step.activity_id !== null && (
                    <Icon
                        icon={ChevronRight}
                        className="size-4 text-text-3"
                        aria-hidden
                    />
                )}
            </span>
        </>
    );

    return step.activity_id === null ? (
        <div className="flex items-center justify-between gap-3 py-3">
            {body}
        </div>
    ) : (
        <Link
            href={`/activities/${step.activity_id}`}
            className="pressable focus-ring flex items-center justify-between gap-3 py-3"
        >
            {body}
        </Link>
    );
}

RecordsShow.layout = appLayout;

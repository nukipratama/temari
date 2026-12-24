import { Deferred, Head, Link, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { useMemo } from 'react';

import type { WeeklySnapshotWithRecap } from '@/types/inertia';

import AiOutageBanner from '@/components/AiOutageBanner';
import HistoryNav from '@/components/history/HistoryNav';
import {
    FeedHeroSkeleton,
    FeedRunsSkeleton,
} from '@/components/history/HistorySkeleton';
import {
    RangeWidenedNote,
    WeekFocusNote,
    type RangeFilterValue,
} from '@/components/history/InlineNote';
import WeekHero from '@/components/history/WeekHero';
import WeekSection from '@/components/history/WeekSection';
import EmptyRunsState from '@/components/run/EmptyRunsState';
import EffortHero from '@/components/temari/EffortHero';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import { appLayout } from '@/layouts/appLayout';
import { revealDelay } from '@/lib/styles';
import { pillButtonVariants } from '@/lib/variants';
import { FEED_WEEKS_PER_PAGE } from '@/types/generated';

import {
    groupByWeek,
    snapshotsByWeekEnding,
    type RunWithDetail,
    type WeekBucket,
} from './weekBuckets';

const DEFERRED = ['runs', 'weeklySnapshots'];
const EMPTY_RELOAD = [
    ...DEFERRED,
    'stravaSync',
    'hasOlderWeeks',
    'hasRunsElsewhere',
    'rangeFilter',
    'rangeAutoWidened',
];

interface RunsIndexProps {
    runs?: ReadonlyArray<RunWithDetail>;
    rangeFilter: RangeFilterValue;
    /** Week deep link (that week's Sunday, YYYY-MM-DD), or null. */
    weekFilter?: string | null;
    /** The deep-linked week is empty, but the athlete has runs in other weeks. */
    hasRunsElsewhere?: boolean;
    /** Server widened the requested range to reach an older run. */
    rangeAutoWidened?: boolean;
    /** Week sections this page asked the server for. */
    weeksShown?: number;
    /** A run exists behind the oldest week on the page. */
    hasOlderWeeks?: boolean;
    weeklySnapshots?: ReadonlyArray<WeeklySnapshotWithRecap>;
}

export default function RunsIndex({
    runs = [],
    rangeFilter,
    weekFilter = null,
    hasRunsElsewhere = false,
    rangeAutoWidened = false,
    weeksShown = FEED_WEEKS_PER_PAGE,
    hasOlderWeeks = false,
    weeklySnapshots = [],
}: Readonly<RunsIndexProps>) {
    const buckets = useMemo(() => groupByWeek(runs), [runs]);
    const snapshotsByWeek = useMemo(
        () => snapshotsByWeekEnding(weeklySnapshots),
        [weeklySnapshots],
    );
    const snapshotOf = (bucket: WeekBucket) =>
        snapshotsByWeek.get(bucket.weekEnding) ?? null;
    const [newest] = buckets;

    return (
        <>
            <Head title="History · Log" />
            <div className="page-hero">
                <Deferred data={DEFERRED} fallback={<FeedHeroSkeleton />}>
                    {() =>
                        newest ? (
                            <WeekHero
                                bucket={newest}
                                snapshot={snapshotOf(newest)}
                            />
                        ) : (
                            <>
                                <h1 className="sr-only">history</h1>
                                {hasRunsElsewhere ? (
                                    <EffortHero
                                        tone="rest"
                                        day={null}
                                        week={null}
                                        pose="sleepy"
                                        voice="no runs that week."
                                    />
                                ) : (
                                    <EmptyRunsState
                                        reloadProps={EMPTY_RELOAD}
                                    />
                                )}
                            </>
                        )
                    }
                </Deferred>
            </div>
            <AiOutageBanner />
            <PageContainer className="flex flex-col gap-4">
                <HistoryNav active="feed" />

                {weekFilter !== null && (
                    <WeekFocusNote weekEnding={weekFilter} />
                )}

                <Deferred data={DEFERRED} fallback={<FeedRunsSkeleton />}>
                    {() => (
                        <div
                            key={weekFilter ?? 'all'}
                            className="flex flex-col gap-6"
                        >
                            {rangeAutoWidened && (
                                <RangeWidenedNote rangeFilter={rangeFilter} />
                            )}
                            {buckets.map((bucket, index) => (
                                <div
                                    key={bucket.weekStart}
                                    className="reveal"
                                    style={revealDelay(index)}
                                >
                                    <WeekSection
                                        bucket={bucket}
                                        snapshot={snapshotOf(bucket)}
                                        inHero={index === 0}
                                        recapOpen={weekFilter !== null}
                                    />
                                </div>
                            ))}
                            {hasOlderWeeks && (
                                <LoadOlderWeeks weeksShown={weeksShown} />
                            )}
                        </div>
                    )}
                </Deferred>
            </PageContainer>
        </>
    );
}

/**
 * A real page, not a reveal. Each press asks the server for two more week
 * sections; `preserveScroll` keeps the weeks already read where they were, and
 * only the list props are refetched.
 */
function LoadOlderWeeks({ weeksShown }: Readonly<{ weeksShown: number }>) {
    const { url } = usePage();
    const next = new URL(url, 'http://history.local');
    next.searchParams.set('weeks', String(weeksShown + FEED_WEEKS_PER_PAGE));

    return (
        <div className="flex justify-center">
            <Link
                href={`${next.pathname}${next.search}`}
                preserveScroll
                preserveState
                only={[
                    'runs',
                    'weeklySnapshots',
                    'weeksShown',
                    'hasOlderWeeks',
                ]}
                className={pillButtonVariants({ tone: 'muted', size: 'xs' })}
            >
                load older weeks
                <Icon icon={ChevronDown} width={12} height={12} aria-hidden />
            </Link>
        </div>
    );
}

RunsIndex.layout = appLayout;

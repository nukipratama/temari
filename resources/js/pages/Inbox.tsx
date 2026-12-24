import { Deferred, Head, Link, router } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { useEffect, useState } from 'react';

import type { InboxItem } from '@/types/inertia';

import { BUCKET_LABEL, groupByBucket } from '@/components/inbox/inboxBuckets';
import InboxRow from '@/components/inbox/InboxRow';
import TemariMascot from '@/components/temari/TemariMascot';
import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import PageHero from '@/components/ui/PageHero';
import { SkeletonRows } from '@/components/ui/Skeleton';
import { useSharedProps } from '@/hooks/useSharedProps';
import { appLayout } from '@/layouts/appLayout';
import { postJson } from '@/lib/http';
import { useTodayIso } from '@/lib/pace';
import { pillButtonVariants } from '@/lib/variants';
import { INBOX_PER_PAGE } from '@/types/generated';

interface InboxProps {
    notifications?: InboxItem[];
    /** Size of the window the server shipped. */
    shown?: number;
    /** Whether anything sits behind that window. */
    hasOlder?: boolean;
    /** Deep-link target from a push tap (`/inbox?item=123`). */
    focusId: number | null;
}

function sendRead(id: number): Promise<void> {
    return postJson(`/api/notifications/${id}/read`)
        .then(() => router.reload({ only: ['unreadNotifications'] }))
        .catch(() => undefined);
}

function sendReadAll(): Promise<void> {
    return postJson('/api/notifications/read-all')
        .then(() => router.reload({ only: ['unreadNotifications'] }))
        .catch(() => undefined);
}

export default function Inbox({
    notifications = [],
    shown,
    hasOlder,
    focusId,
}: Readonly<InboxProps>) {
    const props = useSharedProps();
    const unread = props.unreadNotifications ?? 0;
    const today = useTodayIso();

    const focusTarget =
        notifications.find((item) => item.id === focusId) ?? null;
    // A deep link is the user arriving at that one row, so it counts as read.
    const focusUnreadId =
        focusTarget !== null && focusTarget.read_at === null
            ? focusTarget.id
            : null;

    const [readIds, setReadIds] = useState<ReadonlySet<number>>(
        () => new Set(),
    );

    // The deep-linked row counts as read from the moment it lands, which is a
    // beat after paint since the window is deferred.
    const isRead = (item: InboxItem) =>
        item.read_at !== null ||
        readIds.has(item.id) ||
        item.id === focusUnreadId;

    const markRead = (item: InboxItem) => {
        if (isRead(item)) {
            return;
        }
        setReadIds((previous) => new Set(previous).add(item.id));
        void sendRead(item.id);
    };

    const markAllRead = () => {
        setReadIds(
            (previous) =>
                new Set([...previous, ...notifications.map((item) => item.id)]),
        );
        void sendReadAll();
    };

    useEffect(() => {
        if (focusId === null) {
            return;
        }
        document
            .getElementById(`inbox-item-${focusId}`)
            ?.scrollIntoView({ block: 'center' });
        if (focusUnreadId !== null) {
            void sendRead(focusUnreadId);
        }
    }, [focusId, focusUnreadId]);

    return (
        <>
            <Head title="Inbox" />
            <PageContainer className="flex flex-col gap-4">
                <header>
                    <PageHero size="quote-lg" italic>
                        everything i told you, still here.
                    </PageHero>
                    {unread > 0 && (
                        <div className="mt-2 flex items-baseline justify-between gap-3">
                            <p className="type-label text-text-2">
                                {unread} unread
                            </p>
                            <button
                                type="button"
                                onClick={markAllRead}
                                className="type-label pressable focus-ring hit-area shrink-0 rounded-xs text-text-2 transition hover:text-foreground"
                            >
                                mark all read
                            </button>
                        </div>
                    )}
                </header>

                <Deferred
                    data={['notifications', 'shown', 'hasOlder']}
                    fallback={
                        <Card>
                            <SkeletonRows count={4} />
                        </Card>
                    }
                >
                    {() =>
                        notifications.length === 0 ? (
                            <Card className="flex items-center gap-3.5">
                                <TemariMascot pose="sleepy" size={40} />
                                <div className="min-w-0">
                                    <h2 className="type-title">
                                        nothing here yet.
                                    </h2>
                                    <p className="type-body mt-1 text-text-2">
                                        every run and recap lands here on its
                                        own. nothing for you to do.
                                    </p>
                                </div>
                            </Card>
                        ) : (
                            <div className="flex flex-col gap-4">
                                {groupByBucket(notifications, today).map(
                                    ({ bucket, items }) => (
                                        <Card key={bucket}>
                                            <h2 className="type-title mb-1">
                                                {BUCKET_LABEL[bucket]}
                                            </h2>
                                            {items.map((item) => (
                                                <div
                                                    key={item.id}
                                                    id={`inbox-item-${item.id}`}
                                                >
                                                    <InboxRow
                                                        item={item}
                                                        read={isRead(item)}
                                                        focused={
                                                            item.id === focusId
                                                        }
                                                        onOpen={markRead}
                                                    />
                                                </div>
                                            ))}
                                        </Card>
                                    ),
                                )}

                                {hasOlder && <LoadOlder shown={shown!} />}
                            </div>
                        )
                    }
                </Deferred>
            </PageContainer>
        </>
    );
}

/**
 * A real page, not a reveal. Each press asks the server for twenty more
 * rows; `preserveScroll` keeps what has already been read where it was, and
 * only the list props are refetched.
 */
function LoadOlder({ shown }: Readonly<{ shown: number }>) {
    return (
        <div className="flex justify-center">
            <Link
                href={`/inbox?shown=${shown + INBOX_PER_PAGE}`}
                preserveScroll
                preserveState
                only={['notifications', 'shown', 'hasOlder']}
                className={pillButtonVariants({ tone: 'muted', size: 'xs' })}
            >
                load older
                <Icon icon={ChevronDown} width={12} height={12} aria-hidden />
            </Link>
        </div>
    );
}

Inbox.layout = appLayout;

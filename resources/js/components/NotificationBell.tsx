import { Link, usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';

import type { SharedProps } from '@/types/inertia';

import { Icon } from '@/components/ui/Icon';
import { TOP_BAR_ICON_CLASS } from '@/lib/variants';

export default function NotificationBell() {
    const { url, props } = usePage<SharedProps>();
    const unread = props.unreadNotifications ?? 0;
    const isActive = url.split('?')[0] === '/inbox';

    return (
        <Link
            href="/inbox"
            aria-current={isActive ? 'page' : undefined}
            aria-label={unread > 0 ? `Inbox, ${unread} unread` : 'Inbox'}
            className={TOP_BAR_ICON_CLASS}
        >
            <Icon icon={Bell} width={20} height={20} aria-hidden />
            {unread > 0 && (
                <span
                    aria-hidden
                    className="absolute top-1.25 left-1/2 inline-flex min-w-4 items-center justify-center rounded-full bg-(--bar-badge) px-1 text-xs leading-4 font-bold text-(--bar-badge-ink) tabular-nums"
                >
                    {unread > 9 ? '9+' : unread}
                </span>
            )}
        </Link>
    );
}

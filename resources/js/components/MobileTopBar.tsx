import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Settings } from 'lucide-react';
import { useSyncExternalStore } from 'react';

import type { SharedProps } from '@/types/inertia';

import HeaderBrandMark from '@/components/HeaderBrandMark';
import NotificationBell from '@/components/NotificationBell';
import { Icon } from '@/components/ui/Icon';
import UserAvatarLink from '@/components/UserAvatarLink';
import { backTargetFor } from '@/lib/nav';
import {
    contextualOriginSnapshot,
    parseContextualOrigin,
    subscribeToContextualOrigin,
} from '@/lib/navigationMemory';
import { RACE_PATH } from '@/lib/navRoutes';
import { pendingTabSnapshot, subscribePendingTab } from '@/lib/pendingTab';
import { TOP_BAR_ICON_CLASS } from '@/lib/variants';

/** Pushed screens whose prototype topbar keeps the bell beside the back chevron. */
const PUSHED_WITH_BELL: ReadonlySet<string> = new Set([
    'Profile',
    'Settings/Index',
]);

/**
 * The app's top bar: the wordmark or a back chevron on the left, the bell and
 * avatar on the right, bare on whatever is behind them. `.top-bar` (app.css)
 * colors all of it from the block a page opens on.
 *
 * In normal flow, not `fixed`, so page content never scrolls underneath it; it
 * is raised so a page's `.page-hero` can paint up behind it. It
 * shares PageContainer's column so its ends line up with the content at every
 * width; `max()` keeps the row clear of the notch.
 */
export default function MobileTopBar() {
    const page = usePage<SharedProps>();
    const user = page.props.auth.user;
    const storedOrigin = useSyncExternalStore(
        subscribeToContextualOrigin,
        contextualOriginSnapshot,
        () => null,
    );
    const pending = useSyncExternalStore(
        subscribePendingTab,
        pendingTabSnapshot,
        () => null,
    );
    const screen =
        pending === null
            ? page.component
            : (pending.pushed?.screen ??
              (pending.href.split('?')[0] === RACE_PATH ? 'Race' : null));
    const back =
        screen === null
            ? null
            : backTargetFor(
                  screen,
                  pending?.pushed?.origin ??
                      parseContextualOrigin(storedOrigin),
              );

    return (
        <header
            data-testid="mobile-top-bar"
            className="top-bar relative z-10 mx-auto flex w-full min-[900px]:max-w-column items-center justify-between gap-3 px-4 pt-[max(1rem,env(safe-area-inset-top))] min-[900px]:px-6 min-[1280px]:max-w-column-wide"
        >
            {back ? (
                // Real href, not history.back(): a deep link can open this cold with nothing behind it.
                <Link
                    href={back.href}
                    aria-label={`Back to ${back.label}`}
                    className={TOP_BAR_ICON_CLASS}
                >
                    <Icon icon={ArrowLeft} width={20} height={20} aria-hidden />
                </Link>
            ) : (
                <Link
                    href="/"
                    aria-label="Home"
                    className="pressable focus-ring-top-bar inline-flex min-h-11 min-w-11 items-center rounded-sm"
                >
                    <HeaderBrandMark wordmarkClassName="hidden min-[350px]:inline" />
                </Link>
            )}

            <div className="flex items-center gap-1">
                {screen === 'Profile' && (
                    <Link
                        href="/settings"
                        aria-label="Settings"
                        className={TOP_BAR_ICON_CLASS}
                    >
                        <Icon
                            icon={Settings}
                            width={20}
                            height={20}
                            aria-hidden
                        />
                    </Link>
                )}
                {user &&
                    (back === null || PUSHED_WITH_BELL.has(screen ?? '')) && (
                        <NotificationBell />
                    )}
                {user && back === null && (
                    <UserAvatarLink
                        name={user.name}
                        avatarUrl={user.avatar_url}
                    />
                )}
            </div>
        </header>
    );
}

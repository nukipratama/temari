import type { MouseEvent } from 'react';

import { Link, router, usePage } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

import type { TabId } from '@/lib/nav';
import type { SharedProps } from '@/types/inertia';

import { cn } from '@/lib/cn';
import { defaultTabHrefFor, ITEMS, navTabFor } from '@/lib/nav';
import {
    clearTabMemory,
    parseTabMemory,
    rememberTabLocation,
    subscribeToTabMemory,
    tabMemorySnapshot,
} from '@/lib/navigationMemory';
import { useTodayIso } from '@/lib/pace';
import {
    armPendingTab,
    pendingTabSnapshot,
    subscribePendingTab,
} from '@/lib/pendingTab';

// Tapping the active tab scrolls to top instead of a full Inertia round-trip to the same page.
function scrollToTop(event: MouseEvent<Element>) {
    event.preventDefault();
    const reduced = window.matchMedia(
        '(prefers-reduced-motion: reduce)',
    ).matches;
    window.scrollTo({ top: 0, behavior: reduced ? 'auto' : 'smooth' });
}

function handleActiveTabClick(
    event: MouseEvent<Element>,
    tab: TabId,
    component: string,
    currentUrl: string,
    today: string,
    planSelectedDay: string | null,
) {
    if (window.scrollY > 0) {
        rememberTabLocation(tab, currentUrl, 0);
        scrollToTop(event);
        return;
    }

    event.preventDefault();
    const href = defaultTabHrefFor(tab, currentUrl, today);
    const needsReset =
        currentUrl !== href || (tab === 'plan' && planSelectedDay !== null);

    if (needsReset) {
        if (currentUrl.split('?')[0] !== href.split('?')[0]) {
            armPendingTab(tab, component);
        }
        router.visit(href, { replace: true, preserveState: false });
        clearTabMemory(tab);
    }
}

/**
 * Four named tabs on the page's own ground, centred on the content column at
 * both steps rather than spanning the viewport.
 *
 * The bar lights the tapped tab immediately and reconciles on Inertia's
 * `finish`, so a cancelled or failed visit falls back to the page the app is
 * actually on.
 *
 * Today carries a decorative dot while the inbox has unread rows; the bell is
 * the labelled control, so the dot is a reason to look up, not a second way in.
 */
export default function MobileBottomNav() {
    const { component, props, url } = usePage<SharedProps>();
    const current = navTabFor(component);
    const hasUnread = (props.unreadNotifications ?? 0) > 0;
    const today = useTodayIso();
    const tabs = parseTabMemory(
        useSyncExternalStore(
            subscribeToTabMemory,
            tabMemorySnapshot,
            () => null,
        ),
    );
    const planSelectedDay = tabs.plan?.selectedDay ?? null;
    const pending = useSyncExternalStore(
        subscribePendingTab,
        pendingTabSnapshot,
        () => null,
    );

    const active = pending === null ? current : pending.tab;
    if (active === null) {
        return null;
    }

    return (
        <div className="fixed inset-x-0 bottom-0 z-30 bg-background pr-[max(0.875rem,env(safe-area-inset-right))] pb-[env(safe-area-inset-bottom)] pl-[max(0.875rem,env(safe-area-inset-left))]">
            <nav
                aria-label="Primary"
                className="mx-auto flex min-[900px]:max-w-column min-[1280px]:max-w-column-wide"
            >
                {ITEMS.map((item) => {
                    const isCurrent = current === item.id;
                    const isActive = active === item.id;
                    const TabIcon = item.icon;
                    return (
                        <Link
                            key={item.id}
                            href={tabs[item.id]?.href ?? item.href}
                            aria-current={isCurrent ? 'page' : undefined}
                            onClick={
                                isCurrent
                                    ? (event) =>
                                          handleActiveTabClick(
                                              event,
                                              item.id,
                                              component,
                                              url,
                                              today,
                                              planSelectedDay,
                                          )
                                    : () => armPendingTab(item.id, component)
                            }
                            className={cn(
                                'type-label pressable focus-ring flex flex-1 flex-col items-center gap-0.5 rounded-md pt-2 pb-1.5 lowercase no-underline transition-colors duration-150',
                                isActive ? 'text-foreground' : 'text-text-2',
                            )}
                        >
                            <span
                                key={isActive ? 'active' : 'idle'}
                                data-tab-pill
                                className={cn(
                                    'relative block rounded-full px-4 py-1',
                                    isActive && 'pop-once bg-horizon text-sky',
                                )}
                            >
                                <TabIcon className="size-5" aria-hidden />
                                {item.id === 'today' && hasUnread && (
                                    <span
                                        data-testid="unread-dot"
                                        aria-hidden
                                        className={cn(
                                            'absolute top-0.5 right-3 size-1.5 rounded-full ring-2',
                                            isActive
                                                ? 'bg-sky ring-horizon'
                                                : 'bg-icon-accent ring-background',
                                        )}
                                    />
                                )}
                            </span>
                            {item.label}
                        </Link>
                    );
                })}
            </nav>
        </div>
    );
}

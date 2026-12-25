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
 * A floating glass pill of four named tabs, centred on the content column at
 * both steps rather than spanning the viewport.
 *
 * The pill lights the tapped tab immediately and reconciles on Inertia's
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
        <div className="pointer-events-none fixed inset-x-0 bottom-[max(0.875rem,calc(env(safe-area-inset-bottom)+0.25rem))] z-30 pr-[max(0.875rem,env(safe-area-inset-right))] pl-[max(0.875rem,env(safe-area-inset-left))]">
            <nav
                aria-label="Primary"
                data-bottom-nav
                className="glass pointer-events-auto mx-auto flex gap-0.5 rounded-full p-1.5 min-[900px]:max-w-column min-[1280px]:max-w-column-wide"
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
                                'type-label pressable focus-ring relative flex flex-1 flex-col items-center gap-0.5 rounded-full py-1.5 text-foreground lowercase no-underline transition-colors duration-150 focus-visible:z-10',
                                isActive && 'glass-active',
                            )}
                        >
                            <span
                                key={isActive ? 'active' : 'idle'}
                                className={cn(
                                    'relative block',
                                    isActive && 'pop-once',
                                )}
                            >
                                <TabIcon className="size-5" aria-hidden />
                                {item.id === 'today' && hasUnread && (
                                    <span
                                        data-testid="unread-dot"
                                        aria-hidden
                                        className={cn(
                                            'absolute -top-0.5 -right-1 size-1.5 rounded-full',
                                            isActive
                                                ? 'bg-foreground'
                                                : 'bg-icon-accent',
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

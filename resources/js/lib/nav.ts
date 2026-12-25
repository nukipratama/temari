import {
    CalendarCheck,
    ChartLine,
    RotateCcwClock,
    Sunrise,
} from 'lucide-react';

import type { IconComponent } from '@/components/ui/Icon';
import type { TabId } from '@/lib/navRoutes';

import { navTabFor } from '@/lib/navRoutes';

export { navTabFor } from '@/lib/navRoutes';
export type { TabId } from '@/lib/navRoutes';

export interface NavItem {
    id: TabId;
    label: string;
    href: string;
    icon: IconComponent;
}

export interface BackTarget {
    href: string;
    label: string;
}

/** Pushed screens a run opened from goes back to, with the back label. */
const PUSHED_ORIGINS = {
    'Records/Show': 'Records',
} as const;

export type PushedOrigin = keyof typeof PUSHED_ORIGINS;

/** The screen a run was opened from: a tab, or a pushed screen such as a record page. */
export type ContextualOrigin = { href: string; scrollY: number } & (
    { tab: TabId } | { tab: null; screen: PushedOrigin }
);

export const ITEMS: ReadonlyArray<NavItem> = [
    {
        id: 'today',
        label: 'Today',
        href: '/',
        icon: Sunrise,
    },
    {
        id: 'plan',
        label: 'Plan',
        href: '/plan',
        icon: CalendarCheck,
    },
    {
        id: 'trends',
        label: 'Trends',
        href: '/trends',
        icon: ChartLine,
    },
    {
        id: 'history',
        label: 'History',
        href: '/history',
        icon: RotateCcwClock,
    },
];

const TODAY: BackTarget = { href: '/', label: 'Today' };

export const BACK_TARGETS: Readonly<Record<string, BackTarget>> = {
    'Runs/Show': { href: '/history', label: 'History' },
    Inbox: TODAY,
    Profile: TODAY,
    Race: { href: '/plan', label: 'Plan' },
    'Settings/Index': { href: '/profile', label: 'Profile' },
    'Records/Index': { href: '/trends', label: 'Trends' },
    'Records/Show': { href: '/records', label: 'Records' },
};

export type NavDirection = 'push' | 'pop';

export function isPushedOrigin(component: unknown): component is PushedOrigin {
    return (
        typeof component === 'string' &&
        Object.hasOwn(PUSHED_ORIGINS, component)
    );
}

/** The origin `component` at `href` leaves for a run it opens, or null when it is none. */
export function contextualOriginFor(
    component: string,
    href: string,
    scrollY: number,
): ContextualOrigin | null {
    const tab = navTabFor(component);
    if (tab !== null) {
        return { href, scrollY, tab };
    }

    return isPushedOrigin(component)
        ? { href, scrollY, tab: null, screen: component }
        : null;
}

/** Whether `origin` was left on the screen `component` renders. */
export function originIsScreen(
    origin: ContextualOrigin,
    component: string,
): boolean {
    return origin.tab === null
        ? origin.screen === component
        : origin.tab === navTabFor(component);
}

/** The default tab destination, resetting a calendar to the month of the server's `today`. */
export function defaultTabHrefFor(
    tab: TabId,
    currentHref: string,
    today: string,
): string {
    const query = currentHref.split('?')[1]?.split('#')[0] ?? '';
    if (
        tab === 'history' &&
        new URLSearchParams(query).get('view') === 'calendar'
    ) {
        return `/history?view=calendar&month=${today.slice(0, 7)}`;
    }

    return ITEMS.find((item) => item.id === tab)?.href ?? '/';
}

/**
 * Where a pushed screen's back chevron goes, or null on a tab's own screen.
 * A fixed parent, not `history.back()`: a deep link from a notification or a
 * shared URL opens these cold with nothing behind them.
 */
export function backTargetFor(
    component: string,
    origin: ContextualOrigin | null = null,
): BackTarget | null {
    if (navTabFor(component) !== null) {
        return BACK_TARGETS[component] ?? null;
    }

    if (component === 'Runs/Show' && origin !== null) {
        const label =
            origin.tab === null
                ? PUSHED_ORIGINS[origin.screen]
                : ITEMS.find((candidate) => candidate.id === origin.tab)?.label;
        if (label !== undefined) {
            return { href: origin.href, label };
        }
    }

    return BACK_TARGETS[component] ?? TODAY;
}

import type { router as inertiaRouter } from '@inertiajs/react';

import { useEffect, useEffectEvent } from 'react';

interface Entry {
    close: () => void;
    closed: boolean;
    /** Only Back tells the entry, and leaves it in place, for a page that asks before it is left. */
    stays: boolean;
}

/** One history entry per open overlay, in the order they were pushed. */
const entries: Entry[] = [];
/** Opened while an earlier pop is still on its way, which would take their entry instead. */
const waiting: Entry[] = [];
let popping = false;
/** Entries to pop once the pop on its way has landed; two at once can land as one. */
let owedPops = 0;
/** The page's latest history state and address while an overlay entry sits on top of it. */
let pageState: unknown = null;
let pageUrl = '';

function rememberPage(): void {
    pageState = window.history.state;
    pageUrl = window.location.href;
}

function pushEntry(entry: Entry): void {
    rememberPage();
    window.history.pushState(pageState, '');
    entries.push(entry);
}

/** Keeps the page's state on the entry landed on, or puts the page back when a Back landed on the one before. */
function restorePage(): void {
    const page = new URL(pageUrl);
    if (
        page.pathname === window.location.pathname &&
        page.search === window.location.search
    ) {
        window.history.replaceState(pageState, '');
        pageUrl = window.location.href;
        return;
    }

    owedPops = 0;
    window.history.pushState(pageState, '', pageUrl);
    entries.forEach(() => window.history.pushState(pageState, ''));
}

function pop(count: number): void {
    owedPops += count;
    if (popping) {
        return;
    }

    popping = true;
    rememberPage();
    window.history.go(-owedPops);
    owedPops = 0;
}

function popClosedEntries(): void {
    let count = 0;
    while (entries.at(-1)?.closed === true) {
        entries.pop();
        count++;
    }
    if (count > 0) {
        pop(count);
    }
}

/** A link within the page fires popstate too, but adds an entry instead of taking one. */
function followFragment(): void {
    if (window.location.href === pageUrl) {
        return;
    }

    pageUrl = window.location.href;
    entries.push({ close: () => undefined, closed: true, stays: false });
}

function onPopState(event: PopStateEvent): void {
    if (popping) {
        popping = false;
        event.stopImmediatePropagation();
        // Inertia may have rewritten the overlay's entry (a same-URL visit), so the page underneath keeps that state.
        restorePage();
        if (owedPops > 0) {
            pop(0);
        } else {
            waiting.splice(0).forEach(pushEntry);
        }
        return;
    }

    if (entries.length > 0 && event.state === null && window.location.hash) {
        followFragment();
        return;
    }

    const top = entries.pop();
    if (top === undefined) {
        return;
    }
    event.stopImmediatePropagation();
    restorePage();
    if (top.stays) {
        window.history.pushState(pageState, '');
        entries.push(top);
    }
    top.close();
    popClosedEntries();
}

function closeAll(): number {
    const open = [...entries, ...waiting]
        .filter((entry) => !entry.closed && !entry.stays)
        .reverse();
    const count = entries.length;
    entries.length = 0;
    waiting.length = 0;
    open.forEach((entry) => entry.close());
    return count;
}

function onVisitStart(event: {
    detail: { visit: { preserveState: unknown; prefetch: boolean } };
}): void {
    const { visit } = event.detail;
    if (visit.preserveState || visit.prefetch) {
        return;
    }

    popOverlays();
}

function onBeforeUpdate(event: { detail: { page: { url: string } } }): void {
    if (entries.length + waiting.length === 0) {
        return;
    }

    const next = new URL(event.detail.page.url, window.location.href);
    const here = new URL(window.location.href);
    next.hash = '';
    here.hash = '';
    if (next.href !== here.href) {
        // Inertia pushes this page above the overlay entries, which can no longer be popped from under it.
        closeAll();
    }
}

function onVisitSuccess(): void {
    if (entries.length > 0) {
        rememberPage();
    }
}

/** Takes every overlay entry off the history in one step, telling each overlay it is closed. */
export function popOverlays(): void {
    const count = closeAll();
    if (count > 0) {
        pop(count);
    }
}

/** Leaves the page the way Back would, past every overlay entry on top of it; false when no page is behind it. */
export function goBackPastOverlays(): boolean {
    const behind = window.history.length - 1 - entries.length;
    if (behind < 1) {
        popOverlays();

        return false;
    }

    window.history.go(-(closeAll() + 1));

    return true;
}

/**
 * Must run before Inertia boots: popstate listeners on window fire in
 * registration order, and only an earlier one can keep Inertia from
 * re-rendering the page for a Back that only closed an overlay.
 */
export function installOverlayHistory(router: typeof inertiaRouter): void {
    window.addEventListener('popstate', onPopState);
    router.on('start', onVisitStart);
    router.on('beforeUpdate', onBeforeUpdate);
    router.on('success', onVisitSuccess);
}

/**
 * Gives an open overlay its own history entry, so Android/browser Back closes
 * the topmost overlay instead of leaving the page. Closing any other way pops
 * the entry again, and a page visit that does not preserve state takes every
 * overlay's entry with it before the new page is pushed.
 */
export function useOverlayHistory(
    open: boolean,
    onClose: () => void,
    stays = false,
): void {
    const close = useEffectEvent(onClose);

    useEffect(() => {
        if (!open) {
            return;
        }

        const entry: Entry = { close: () => close(), closed: false, stays };
        if (popping) {
            waiting.push(entry);
        } else {
            pushEntry(entry);
        }

        return () => {
            if (waiting.includes(entry)) {
                waiting.splice(waiting.indexOf(entry), 1);
            }
            if (entries.includes(entry)) {
                entry.closed = true;
                popClosedEntries();
            }
        };
    }, [open, stays]);
}

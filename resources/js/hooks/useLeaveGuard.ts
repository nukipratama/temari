import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';

import {
    goBackPastOverlays,
    popOverlays,
    useOverlayHistory,
} from '@/hooks/useOverlayHistory';

/** What the runner was doing when the page held them; Back has no action of its own. */
type Exit = 'back' | { action: () => void };

/**
 * Holds the page while `active`: a link away, Back and `confirmLeave` wait for
 * an answer, and closing the page gets the browser's own warning. `leave` then
 * goes where the runner was heading, `stay` forgets it. Back goes to `backHref`
 * when the page was opened with nothing behind it.
 */
export function useLeaveGuard(active: boolean, backHref: string) {
    const [exit, setExit] = useState<Exit | null>(null);
    const [leaving, setLeaving] = useState(false);
    const leavingRef = useRef(false);
    const armed = active && !leaving;
    if (!active && exit !== null) {
        setExit(null);
    }

    const markLeaving = (value: boolean) => {
        leavingRef.current = value;
        setLeaving(value);
    };

    useOverlayHistory(armed, () => setExit('back'), true);

    const holdVisit = useEffectEvent(
        (visit: { method: string; url: URL }): false | undefined => {
            if (
                leavingRef.current ||
                visit.method !== 'get' ||
                visit.url.pathname === window.location.pathname
            ) {
                return undefined;
            }

            setExit({ action: () => router.visit(visit.url.href) });

            return false;
        },
    );

    useEffect(() => {
        if (!armed) {
            return;
        }

        const offBefore = router.on('before', (event) =>
            holdVisit(event.detail.visit),
        );
        const onBeforeUnload = (event: BeforeUnloadEvent) =>
            event.preventDefault();
        window.addEventListener('beforeunload', onBeforeUnload);

        return () => {
            offBefore();
            window.removeEventListener('beforeunload', onBeforeUnload);
        };
    }, [armed]);

    const guardAgain = useEffectEvent(() => markLeaving(false));

    useEffect(() => {
        if (!leaving) {
            return;
        }

        const offNetworkError = router.on('networkError', () => guardAgain());
        const offHttpException = router.on('httpException', () => guardAgain());

        return () => {
            offNetworkError();
            offHttpException();
        };
    }, [leaving]);

    return {
        asking: exit !== null,
        stay: () => setExit(null),
        leave: () => {
            if (exit === null) {
                return;
            }

            markLeaving(true);
            if (exit === 'back') {
                if (!goBackPastOverlays()) {
                    router.visit(backHref);
                }
            } else {
                popOverlays();
                exit.action();
            }
            setExit(null);
        },
        confirmLeave: (action: () => void) => {
            if (armed) {
                setExit({ action });
            } else {
                action();
            }
        },
    };
}

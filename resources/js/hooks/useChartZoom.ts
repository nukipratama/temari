import { useRemember } from '@inertiajs/react';
import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
    type KeyboardEvent as ReactKeyboardEvent,
    type RefObject,
} from 'react';

import {
    clampWindow,
    isZoomed,
    panBy,
    zoomAround,
    type ZoomWindow,
} from '@/lib/chartZoom';

const KEY_STEP = 2;
const WHEEL_SENSITIVITY = 0.01;
const REMEMBER_DELAY_MS = 300;

interface Touch {
    x: number;
    y: number;
}

/**
 * The visible slice of a chart's date range and the gestures that change it:
 * two-finger pinch and drag on touch, ctrl or ⌘ + wheel (a trackpad pinch) to
 * zoom and a sideways or shift + wheel to pan on desktop, and +, - and 0 on
 * the keyboard. A plain vertical wheel and a one-finger drag stay with the
 * page and the chart's own scrub, which asks `isPinching()` to stand aside.
 * The window survives leaving the page and coming back through history.
 */
export function useChartZoom({
    target,
    full,
    minSpan,
    xFraction,
    rememberKey,
    enabled,
    initial = null,
}: Readonly<{
    target: RefObject<HTMLElement | null>;
    full: ZoomWindow;
    minSpan: number;
    /** Where a clientX falls across the plot: 0 at its left edge, 1 at its right. */
    xFraction: (clientX: number) => number;
    rememberKey: string;
    /** Whether the chart element is rendered; the gestures attach once it is. */
    enabled: boolean;
    /** The window before any zoom; null shows the full range. */
    initial?: ZoomWindow | null;
}>) {
    const [remembered, remember] = useRemember<ZoomWindow | null>(
        initial,
        rememberKey,
    );
    const [requested, setRequested] = useState(remembered);
    const view = clampWindow(requested ?? full, full, minSpan);

    const latestRef = useRef({ view, full, minSpan, xFraction });
    useLayoutEffect(() => {
        latestRef.current = { view, full, minSpan, xFraction };
    });

    useEffect(() => {
        const timer = setTimeout(() => remember(requested), REMEMBER_DELAY_MS);
        return () => clearTimeout(timer);
    }, [requested, remember]);

    const touchesRef = useRef(new Map<number, Touch>());
    const pinchingRef = useRef(false);
    const isPinching = useCallback(() => pinchingRef.current, []);

    useEffect(() => {
        const element = target.current;
        if (element === null) {
            return;
        }

        function domainAt(clientX: number): number {
            const { view: current, xFraction: fraction } = latestRef.current;
            return (
                current.start +
                Math.min(Math.max(fraction(clientX), 0), 1) *
                    (current.end - current.start)
            );
        }

        function spanPerPixel(): number {
            const { view: current, xFraction: fraction } = latestRef.current;
            return (fraction(1) - fraction(0)) * (current.end - current.start);
        }

        // Two fingers move in one frame, before React renders the first move.
        function request(next: ZoomWindow) {
            const latest = latestRef.current;
            latestRef.current = {
                ...latest,
                view: clampWindow(next, latest.full, latest.minSpan),
            };
            setRequested(next);
        }

        function pair(): [Touch, Touch] | null {
            const [a, b] = Array.from(touchesRef.current.values());
            return a === undefined || b === undefined ? null : [a, b];
        }

        function onPointerDown(event: PointerEvent) {
            touchesRef.current.set(event.pointerId, {
                x: event.clientX,
                y: event.clientY,
            });
            if (touchesRef.current.size >= 2) {
                pinchingRef.current = true;
            }
        }

        function onPointerMove(event: PointerEvent) {
            const before = pair();
            if (before === null || !touchesRef.current.has(event.pointerId)) {
                return;
            }
            touchesRef.current.set(event.pointerId, {
                x: event.clientX,
                y: event.clientY,
            });
            const after = pair() ?? before;

            const {
                view: current,
                full: range,
                minSpan: min,
            } = latestRef.current;
            const gap = (touches: [Touch, Touch]) =>
                Math.hypot(
                    touches[0].x - touches[1].x,
                    touches[0].y - touches[1].y,
                );
            const middle = (touches: [Touch, Touch]) =>
                (touches[0].x + touches[1].x) / 2;
            const factor =
                gap(before) > 0 && gap(after) > 0
                    ? gap(after) / gap(before)
                    : 1;

            const zoomed = zoomAround(
                current,
                range,
                domainAt(middle(before)),
                factor,
                min,
            );
            const shift =
                -(middle(after) - middle(before)) *
                spanPerPixel() *
                ((zoomed.end - zoomed.start) / (current.end - current.start));
            request(panBy(zoomed, range, shift));
        }

        function onPointerEnd(event: PointerEvent) {
            touchesRef.current.delete(event.pointerId);
            if (touchesRef.current.size === 0) {
                pinchingRef.current = false;
            }
        }

        function onWheel(event: WheelEvent) {
            const {
                view: current,
                full: range,
                minSpan: min,
            } = latestRef.current;
            if (event.ctrlKey || event.metaKey) {
                event.preventDefault();
                request(
                    zoomAround(
                        current,
                        range,
                        domainAt(event.clientX),
                        Math.exp(-event.deltaY * WHEEL_SENSITIVITY),
                        min,
                    ),
                );
                return;
            }
            const sideways = event.shiftKey
                ? event.deltaY || event.deltaX
                : Math.abs(event.deltaX) > Math.abs(event.deltaY)
                  ? event.deltaX
                  : 0;
            if (sideways === 0 || !isZoomed(current, range)) {
                return;
            }
            event.preventDefault();
            request(panBy(current, range, sideways * spanPerPixel()));
        }

        element.addEventListener('pointerdown', onPointerDown);
        element.addEventListener('pointermove', onPointerMove);
        element.addEventListener('wheel', onWheel, { passive: false });
        // A finger can lift off outside the chart, e.g. over a tooltip that closed.
        window.addEventListener('pointerup', onPointerEnd);
        window.addEventListener('pointercancel', onPointerEnd);
        return () => {
            element.removeEventListener('pointerdown', onPointerDown);
            element.removeEventListener('pointermove', onPointerMove);
            element.removeEventListener('wheel', onWheel);
            window.removeEventListener('pointerup', onPointerEnd);
            window.removeEventListener('pointercancel', onPointerEnd);
        };
    }, [target, enabled]);

    function zoomBy(factor: number, focus?: number) {
        setRequested(
            zoomAround(
                view,
                full,
                focus ?? (view.start + view.end) / 2,
                factor,
                minSpan,
            ),
        );
    }

    return {
        window: view,
        /** Shows `next`, or the full range for null. */
        show: setRequested,
        /** Moves the window just enough to bring `value` into view. */
        reveal(value: number) {
            if (value < view.start) {
                setRequested(panBy(view, full, value - view.start));
            } else if (value > view.end) {
                setRequested(panBy(view, full, value - view.end));
            }
        },
        isPinching,
        /** Zooms on +, - and 0 around `focus`; returns whether the key was one of them. */
        handleKey(event: ReactKeyboardEvent, focus?: number): boolean {
            if (event.ctrlKey || event.metaKey || event.altKey) {
                return false;
            }
            if (event.key === '+' || event.key === '=') {
                zoomBy(KEY_STEP, focus);
            } else if (event.key === '-' || event.key === '_') {
                zoomBy(1 / KEY_STEP, focus);
            } else if (event.key === '0') {
                setRequested(null);
            } else {
                return false;
            }
            event.preventDefault();
            return true;
        },
    };
}

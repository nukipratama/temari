export interface ZoomWindow {
    start: number;
    end: number;
}

/** Places a window of `span` at `start`, inside the range and ending exactly on its end when it stops there. */
function place(start: number, span: number, full: ZoomWindow): ZoomWindow {
    const last = full.end - span;
    const placed = Math.min(Math.max(start, full.start), last);

    return { start: placed, end: placed === last ? full.end : placed + span };
}

export function clampWindow(
    window: ZoomWindow,
    full: ZoomWindow,
    minSpan: number,
): ZoomWindow {
    const current = window.end - window.start;
    const span = Math.min(Math.max(current, minSpan), full.end - full.start);
    if (
        span === current &&
        window.start >= full.start &&
        window.end <= full.end
    ) {
        return window;
    }

    return place((window.start + window.end) / 2 - span / 2, span, full);
}

/** Scales the span by 1/factor (above 1 zooms in) and keeps `focus` where it sat on screen. */
export function zoomAround(
    window: ZoomWindow,
    full: ZoomWindow,
    focus: number,
    factor: number,
    minSpan: number,
): ZoomWindow {
    const span = window.end - window.start;
    const nextSpan = Math.min(
        Math.max(span / factor, minSpan),
        full.end - full.start,
    );

    return place(
        focus - ((focus - window.start) / span) * nextSpan,
        nextSpan,
        full,
    );
}

export function panBy(
    window: ZoomWindow,
    full: ZoomWindow,
    delta: number,
): ZoomWindow {
    return place(window.start + delta, window.end - window.start, full);
}

export function trailingWindow(full: ZoomWindow, length: number): ZoomWindow {
    return { start: Math.max(full.end - length, full.start), end: full.end };
}

export function isZoomed(window: ZoomWindow, full: ZoomWindow): boolean {
    return window.start > full.start || window.end < full.end;
}

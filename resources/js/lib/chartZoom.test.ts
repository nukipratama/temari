import { describe, expect, it } from 'vitest';

import {
    clampWindow,
    isZoomed,
    panBy,
    trailingWindow,
    zoomAround,
} from './chartZoom';

const FULL = { start: 0, end: 100 };

describe('zoomAround', () => {
    it('halves the span and keeps the focus at the same place on screen', () => {
        expect(zoomAround(FULL, FULL, 50, 2, 1)).toEqual({
            start: 25,
            end: 75,
        });
        expect(zoomAround(FULL, FULL, 80, 2, 1)).toEqual({
            start: 40,
            end: 90,
        });
    });

    it('zooms out around the focus and never past the full range', () => {
        expect(zoomAround({ start: 40, end: 60 }, FULL, 50, 0.5, 1)).toEqual({
            start: 30,
            end: 70,
        });
        expect(zoomAround({ start: 0, end: 50 }, FULL, 10, 0.25, 1)).toEqual(
            FULL,
        );
    });

    it('stops at the minimum span', () => {
        expect(zoomAround({ start: 40, end: 60 }, FULL, 50, 100, 10)).toEqual({
            start: 45,
            end: 55,
        });
    });

    it('shifts a window that would leave the range back inside it', () => {
        expect(zoomAround({ start: 0, end: 20 }, FULL, 0, 0.5, 1)).toEqual({
            start: 0,
            end: 40,
        });
        expect(zoomAround({ start: 80, end: 100 }, FULL, 100, 0.5, 1)).toEqual({
            start: 60,
            end: 100,
        });
    });
});

describe('panBy', () => {
    it('moves the window by the delta and stops at either edge', () => {
        const window = { start: 20, end: 40 };
        expect(panBy(window, FULL, 10)).toEqual({ start: 30, end: 50 });
        expect(panBy(window, FULL, -50)).toEqual({ start: 0, end: 20 });
        expect(panBy(window, FULL, 500)).toEqual({ start: 80, end: 100 });
    });
});

describe('clampWindow', () => {
    it('widens a window narrower than the minimum around its middle', () => {
        expect(clampWindow({ start: 50, end: 52 }, FULL, 10)).toEqual({
            start: 46,
            end: 56,
        });
    });

    it('returns the full range when the minimum span exceeds it', () => {
        expect(clampWindow({ start: 50, end: 52 }, FULL, 500)).toEqual(FULL);
    });

    it('ends exactly at the range end when it stops there', () => {
        const year = { start: 0, end: 364 };
        const zoomed = zoomAround({ start: 274, end: 364 }, year, 364, 1.3, 7);

        expect(zoomed.end).toBe(364);
        expect(clampWindow(zoomed, year, 7).end).toBe(364);
    });
});

describe('trailingWindow', () => {
    it('ends at the range end and spans the given length', () => {
        expect(trailingWindow(FULL, 30)).toEqual({ start: 70, end: 100 });
    });

    it('is the full range when the length covers it', () => {
        expect(trailingWindow(FULL, 365)).toEqual(FULL);
    });
});

describe('isZoomed', () => {
    it('is false only for the full range', () => {
        expect(isZoomed(FULL, FULL)).toBe(false);
        expect(isZoomed({ start: 0, end: 99 }, FULL)).toBe(true);
    });
});

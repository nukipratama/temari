import type { KeyboardEvent as ReactKeyboardEvent } from 'react';

import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import type { ZoomWindow } from '@/lib/chartZoom';

import { useChartZoom } from './useChartZoom';

const FULL: ZoomWindow = { start: 0, end: 100 };

function setup(initial: ZoomWindow | null = null) {
    const element = document.createElement('div');
    document.body.append(element);
    const hook = renderHook(() =>
        useChartZoom({
            target: { current: element },
            full: FULL,
            minSpan: 10,
            xFraction: (clientX) => clientX / 100,
            rememberKey: 'zoom:test',
            enabled: true,
            initial,
        }),
    );
    return { element, hook };
}

function wheel(element: HTMLElement, init: WheelEventInit): WheelEvent {
    const event = new WheelEvent('wheel', { cancelable: true, ...init });
    act(() => {
        element.dispatchEvent(event);
    });
    return event;
}

function pointer(
    target: EventTarget,
    type: string,
    pointerId: number,
    clientX: number,
) {
    act(() => {
        target.dispatchEvent(
            new PointerEvent(type, { pointerId, clientX, bubbles: true }),
        );
    });
}

function key(name: string) {
    const preventDefault = vi.fn();
    return {
        event: { key: name, preventDefault } as unknown as ReactKeyboardEvent,
        preventDefault,
    };
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('useChartZoom', () => {
    it('starts on the initial window, or the full range without one', () => {
        expect(setup().hook.result.current.window).toEqual(FULL);

        const { result } = setup({ start: 70, end: 100 }).hook;
        expect(result.current.window).toEqual({ start: 70, end: 100 });
    });

    it('attaches its gestures once the chart it zooms renders', () => {
        const element = document.createElement('div');
        document.body.append(element);
        const target: { current: HTMLElement | null } = { current: null };
        const { result, rerender } = renderHook(
            ({ enabled }: { enabled: boolean }) =>
                useChartZoom({
                    target,
                    full: FULL,
                    minSpan: 10,
                    xFraction: (clientX) => clientX / 100,
                    rememberKey: 'zoom:test',
                    enabled,
                }),
            { initialProps: { enabled: false } },
        );

        target.current = element;
        rerender({ enabled: true });
        wheel(element, {
            deltaY: -100 * Math.log(2),
            clientX: 50,
            ctrlKey: true,
        });

        expect(
            result.current.window.end - result.current.window.start,
        ).toBeCloseTo(50);
    });

    it('zooms around the pointer on ctrl + wheel and leaves a plain scroll to the page', () => {
        const { element, hook } = setup();

        const plain = wheel(element, { deltaY: 40, clientX: 50 });
        expect(plain.defaultPrevented).toBe(false);
        expect(hook.result.current.window).toEqual(FULL);

        const pinch = wheel(element, {
            deltaY: -100 * Math.log(2),
            clientX: 50,
            ctrlKey: true,
        });
        expect(pinch.defaultPrevented).toBe(true);
        expect(hook.result.current.window.start).toBeCloseTo(25);
        expect(hook.result.current.window.end).toBeCloseTo(75);
    });

    it('pans on a sideways or shift wheel, but only once zoomed in', () => {
        const { element, hook } = setup();
        expect(wheel(element, { deltaX: 30 }).defaultPrevented).toBe(false);

        act(() => hook.result.current.show({ start: 20, end: 40 }));
        expect(wheel(element, { deltaX: 50 }).defaultPrevented).toBe(true);
        expect(hook.result.current.window).toEqual({ start: 30, end: 50 });

        wheel(element, { deltaY: -50, shiftKey: true });
        expect(hook.result.current.window).toEqual({ start: 20, end: 40 });
    });

    it('zooms with two fingers spreading apart and pinches until both lift', () => {
        const { element, hook } = setup();

        pointer(element, 'pointerdown', 1, 40);
        expect(hook.result.current.isPinching()).toBe(false);
        pointer(element, 'pointerdown', 2, 60);
        expect(hook.result.current.isPinching()).toBe(true);

        pointer(element, 'pointermove', 1, 30);
        pointer(element, 'pointermove', 2, 70);
        const { start, end } = hook.result.current.window;
        expect(end - start).toBeCloseTo(50);
        expect((start + end) / 2).toBeCloseTo(50, 0);

        pointer(window, 'pointerup', 1, 30);
        expect(hook.result.current.isPinching()).toBe(true);
        pointer(window, 'pointerup', 2, 70);
        expect(hook.result.current.isPinching()).toBe(false);
    });

    it('counts both fingers when they move before the next render', () => {
        const { element, hook } = setup();

        pointer(element, 'pointerdown', 1, 40);
        pointer(element, 'pointerdown', 2, 60);
        act(() => {
            for (const [pointerId, clientX] of [
                [1, 30],
                [2, 70],
            ] as const) {
                element.dispatchEvent(
                    new PointerEvent('pointermove', {
                        pointerId,
                        clientX,
                        bubbles: true,
                    }),
                );
            }
        });

        const { start, end } = hook.result.current.window;
        expect(end - start).toBeCloseTo(50);
        expect((start + end) / 2).toBeCloseTo(50, 0);
    });

    it('pans when two fingers move together', () => {
        const { element, hook } = setup({ start: 40, end: 60 });

        pointer(element, 'pointerdown', 1, 40);
        pointer(element, 'pointerdown', 2, 60);
        pointer(element, 'pointermove', 1, 30);
        pointer(element, 'pointermove', 2, 50);

        const { start, end } = hook.result.current.window;
        expect(end - start).toBeCloseTo(20);
        expect(start).toBeGreaterThan(40);
    });

    it('ignores a single finger, which belongs to the scrub', () => {
        const { element, hook } = setup();

        pointer(element, 'pointerdown', 1, 40);
        pointer(element, 'pointermove', 1, 80);

        expect(hook.result.current.window).toEqual(FULL);
    });

    it('zooms in and out with + and -, resets with 0, and leaves other keys alone', () => {
        const { result } = setup().hook;

        const plus = key('+');
        act(() => {
            expect(result.current.handleKey(plus.event, 80)).toBe(true);
        });
        expect(plus.preventDefault).toHaveBeenCalled();
        expect(result.current.window).toEqual({ start: 40, end: 90 });

        act(() => {
            result.current.handleKey(key('-').event, 80);
        });
        expect(result.current.window).toEqual(FULL);

        act(() => {
            result.current.handleKey(key('=').event);
        });
        expect(result.current.window).toEqual({ start: 25, end: 75 });

        act(() => {
            result.current.handleKey(key('0').event);
        });
        expect(result.current.window).toEqual(FULL);

        expect(result.current.handleKey(key('ArrowLeft').event)).toBe(false);
    });

    it('leaves ctrl, ⌘ and alt with +, - and 0 to the browser', () => {
        const { result } = setup().hook;

        for (const modifier of ['ctrlKey', 'metaKey', 'altKey']) {
            const plus = key('+');
            Object.assign(plus.event, { [modifier]: true });
            act(() => {
                expect(result.current.handleKey(plus.event)).toBe(false);
            });
            expect(plus.preventDefault).not.toHaveBeenCalled();
        }
        expect(result.current.window).toEqual(FULL);
    });

    it('moves the window just enough to reveal a value outside it', () => {
        const { result } = setup({ start: 40, end: 60 }).hook;

        act(() => result.current.reveal(70));
        expect(result.current.window).toEqual({ start: 50, end: 70 });

        act(() => result.current.reveal(10));
        expect(result.current.window).toEqual({ start: 10, end: 30 });

        act(() => result.current.reveal(20));
        expect(result.current.window).toEqual({ start: 10, end: 30 });
    });
});

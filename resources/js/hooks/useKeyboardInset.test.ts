import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { useKeyboardInset } from './useKeyboardInset';

function stubViewport(height: number, scale = 1) {
    const view = Object.assign(new EventTarget(), {
        height,
        offsetTop: 0,
        scale,
    });
    vi.stubGlobal('visualViewport', view);

    return view;
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('useKeyboardInset', () => {
    it('is nothing where the browser reports no visual viewport', () => {
        vi.stubGlobal('visualViewport', null);

        expect(renderHook(() => useKeyboardInset()).result.current).toBe(0);
    });

    it('follows the keyboard up and down', () => {
        const view = stubViewport(window.innerHeight);
        const { result } = renderHook(() => useKeyboardInset());
        expect(result.current).toBe(0);

        act(() => {
            view.height = window.innerHeight - 300;
            view.dispatchEvent(new Event('resize'));
        });
        expect(result.current).toBe(300);

        act(() => {
            view.offsetTop = 40;
            view.dispatchEvent(new Event('scroll'));
        });
        expect(result.current).toBe(260);
    });

    it('does not take a pinch zoom for a keyboard', () => {
        stubViewport(window.innerHeight / 2, 2);

        expect(renderHook(() => useKeyboardInset()).result.current).toBe(0);
    });
});
